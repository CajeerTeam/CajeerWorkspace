#!/usr/bin/env python3
"""Read-only fleet observation via authenticated operator transport, not a rollout authority."""
import argparse
import datetime as dt
import json
import os
from pathlib import Path
import re
import sys
import update_schedule as schedule
import update_install as ui
import update_package as pkg
import update_rollout as rollout

require = ui.require
SITE = re.compile(r'[A-Za-z0-9][A-Za-z0-9_.-]{0,63}')


def age(value, instant):
    t = dt.datetime.fromisoformat(value)
    require(t.tzinfo is not None, 'Timestamp needs offset')
    return (instant-t).total_seconds()


def snapshot(state, site):
    require(SITE.fullmatch(site), 'Invalid site ID')
    with ui.exclusive(state/'schedule.lock'):
        s = schedule.load(state)
        c = schedule.config(schedule.load_config(state))
        installed = ui.current(Path(c['root']))
        target = None
        decision = 'unknown'
        checked = None
        instant = schedule.now()
        report_path = state/'report.json'
        if report_path.exists():
            r = ui.read_json(schedule.trusted_file(str(report_path)), 131072)
            if (r.get('installed_version') == installed and pkg.HEX.fullmatch(os.environ.get('WORKSPACE_UPDATE_KEY_SHA256','')) and r.get('trust_pin') == os.environ.get('WORKSPACE_UPDATE_KEY_SHA256')
                    and r.get('status') in ('compatible','current','downloaded','planned') and 'release' in r
                    and -60 <= age(r['checked_at'], instant) <= 86400):
                i = schedule.identity(r['release'])
                if i['release_key_sha256'] == r['trust_pin'] and (i['channel'] == 'stable' or c['channel'] == 'preview' and i['channel'] == 'preview'):
                    target, checked = i, r['checked_at']
        # A healthy pilot is evidence only for its exact completed transaction and installed version.
        h = s['healthy']; pilot_evidence = False
        if c['role'] == 'pilot' and h and not s['pending']:
            i = h['release']; j = schedule.active_journal(state)
            if (j and j['phase'] == 'completed' and j['id'] == h['transaction'] and j['target'] == installed == i['version']
                    and j['metadata_sha256'] == i['metadata_sha256'] and j['package_sha256'] == i['package_sha256']
                    and i['release_key_sha256'] == os.environ.get('WORKSPACE_UPDATE_KEY_SHA256')
                    and 0 <= age(h['at'], instant) <= 7*86400):
                pilot_evidence = True
                # Never replace a newer candidate with evidence for an older installed release.
                if target is None or target == i:
                    target, checked = i, h['at']
        if s['pending']:
            decision = 'recovery_required'
        elif s['paused'] or not s['enabled']:
            decision = 'paused' if s['paused'] else 'disabled'
        elif target:
            if c['role'] == 'pilot' and (not pilot_evidence or h['release'] != target):
                decision = 'not_approved'
            else:
                decision = 'approved' if schedule.approval(c,target,instant) else 'not_approved'
        observed_status=s['status']
        if 'rollout' in c:
            require(site==c['rollout']['site'],'Snapshot site does not match rollout inventory')
            if target:
                try:
                    root,_,_,_=rollout.settings(c)
                    with ui.exclusive(root/'rollout.lock'):
                        _,_,group=rollout.load(c,target)
                        gate=rollout.status(group,site)
                        if gate in ('rollout_halted','waiting_for_pilot_group'):
                            observed_status=gate
                            if decision=='approved':decision='not_approved'
                except BlockingIOError:
                    observed_status='rollout_busy'
                    if decision=='approved':decision='not_approved'
                except (OSError,ValueError,TypeError,KeyError):
                    observed_status='rollout_unavailable'
                    if decision=='approved':decision='not_approved'
        return {'format':1,'site':site,'observed_at':instant.isoformat(),'installed_version':installed,
                'channel':c['channel'],'role':c['role'],'enabled':s['enabled'],'paused':s['paused'],
                'pending':bool(s['pending']),'status':observed_status,'target_version':target['version'] if target else None,
                'metadata_sha256':target['metadata_sha256'] if target else None,'package_sha256':target['package_sha256'] if target else None,
                'checked_at':checked,'decision':decision}


def validate(r, site, instant):
    fields = {'format','site','observed_at','installed_version','channel','role','enabled','paused','pending','status','target_version','metadata_sha256','package_sha256','checked_at','decision'}
    require(isinstance(r,dict) and set(r)==fields and r['format']==1 and r['site']==site, 'Invalid site report')
    require(-60 <= age(r['observed_at'],instant), 'Future site report')
    require(isinstance(r['installed_version'],str) and pkg.VERSION.fullmatch(r['installed_version']), 'Invalid installed version')
    require(r['channel'] in ('stable','preview') and r['role'] in ('pilot','follower'), 'Invalid rollout policy')
    require(all(type(r[k]) is bool for k in ('enabled','paused','pending')), 'Invalid flags')
    require(isinstance(r['status'],str) and re.fullmatch(r'[a-z_]{1,64}',r['status']), 'Invalid scheduler state')
    require(r['decision'] in ('approved','not_approved','unknown','recovery_required','paused','disabled'), 'Invalid decision')
    if r['target_version'] is None:
        require(all(r[k] is None for k in ('metadata_sha256','package_sha256','checked_at')) and r['decision'] not in ('approved','not_approved'), 'Missing release identity')
    else:
        require(pkg.VERSION.fullmatch(r['target_version']) and all(pkg.HEX.fullmatch(r[k]) for k in ('metadata_sha256','package_sha256')), 'Invalid release identity')
        require(-60 <= age(r['checked_at'],instant), 'Future release observation')
    require(not (r['decision']=='approved' and (not r['enabled'] or r['paused'] or r['pending'])), 'Inconsistent approval')
    return r


def collect(state, inventory):
    sites = ui.read_json(schedule.trusted_file(inventory),65536)
    require(isinstance(sites,dict) and 1<=len(sites)<=100 and all(SITE.fullmatch(k) and isinstance(v,str) for k,v in sites.items()), 'Invalid site inventory')
    instant=schedule.now(); rows=[]
    for site,path in sorted(sites.items()):
        try:
            r=validate(ui.read_json(schedule.trusted_file(path),16384),site,instant)
            rows.append({'site':site,'report':r})
        except (OSError,ValueError,TypeError,KeyError,AttributeError):
            rows.append({'site':site,'report':None})
    result={'format':1,'collected_at':instant.isoformat(),'sites':rows}
    with ui.exclusive(state/'fleet.lock'):
        ui.atomic_json(state/'fleet-report.json',result,0o640)
    return result


def main():
    p=argparse.ArgumentParser(description=__doc__);p.add_argument('action',choices=['snapshot','collect']);p.add_argument('value');a=p.parse_args()
    os.umask(0o077)
    try:
        require(os.geteuid()!=0,'Run as dedicated update operator')
        state=ui.directory(Path(os.environ['WORKSPACE_UPDATE_STATE_DIR']))
        result=snapshot(state,a.value) if a.action=='snapshot' else collect(state,a.value)
        print(json.dumps(result,ensure_ascii=False));return 0
    except (OSError,ValueError,TypeError,KeyError,RuntimeError,AttributeError) as e:
        print('Fleet observation failed: '+str(e)[:250],file=sys.stderr);return 1

if __name__=='__main__': sys.exit(main())
