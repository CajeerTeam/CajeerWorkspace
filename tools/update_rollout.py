"""Shared, fail-closed rollout journal. All participating schedulers share a trusted filesystem."""
import hashlib
import json
from pathlib import Path
import re
import os
import datetime as dt
import update_install as ui
import recovery

SITE=re.compile(r'[A-Za-z0-9][A-Za-z0-9_.-]{0,63}')
HEX=re.compile(r'[a-f0-9]{64}')
require=ui.require


def settings(c):
    # Lazy import avoids a cycle with the scheduler.
    from update_schedule import trusted_file
    g=c['rollout']; require(isinstance(g,dict) and set(g)=={'inventory','site'},'Invalid rollout config')
    p=trusted_file(g['inventory']); root=ui.directory(p.parent,private=True)
    require(root.stat().st_uid==os.geteuid(),'Shared rollout directory must belong to update operator')
    raw=ui.read_json(p,65536)
    require(isinstance(raw,dict) and set(raw)=={'format','sites'} and raw['format']==1,'Invalid rollout inventory')
    sites=raw['sites']; require(isinstance(sites,dict) and 2<=len(sites)<=100 and all(SITE.fullmatch(k) and v in ('pilot','follower') for k,v in sites.items()),'Invalid rollout sites')
    require('pilot' in sites.values() and 'follower' in sites.values() and sites.get(g['site'])==c['role'],'Rollout role mismatch')
    return root,g['site'],sites,hashlib.sha256(recovery.canonical(raw)).hexdigest()


def load(c,i):
    root,site,sites,digest=settings(c)
    require(HEX.fullmatch(i['metadata_sha256']),'Invalid release identity')
    p=root/('rollout-'+i['metadata_sha256']+'.json')
    if p.exists() or p.is_symlink():
        data=ui.read_json(p,131072)
        require(data['release']==i and data['inventory']==digest and set(data['sites'])==set(sites),'Rollout identity/inventory changed')
    else:
        data={'format':1,'release':i,'inventory':digest,'halted':False,'sites':{k:{'role':v,'status':'waiting','at':None} for k,v in sites.items()}}
    require(data['format']==1 and type(data['halted']) is bool and all(data['sites'][k]['role']==v and data['sites'][k]['status'] in ('waiting','installing','healthy','failed') for k,v in sites.items()),'Invalid rollout state')
    return p,site,data


def save(p,data):
    ui.atomic_json(p,data)


def healthy(r):
    if r['status']!='healthy' or not isinstance(r.get('at'),str):return False
    try:
        age=(dt.datetime.now(dt.timezone.utc)-dt.datetime.fromisoformat(r['at'])).total_seconds()
        return -60<=age<=7*86400
    except (ValueError,TypeError):return False

def status(data,site):
    if data['halted'] or any(r['status'] in ('installing','failed') for r in data['sites'].values()):return 'rollout_halted'
    current=data['sites'][site]
    if current['status']=='healthy':return 'rollout_already_healthy'
    if current['role']=='follower' and any(not healthy(r) for r in data['sites'].values() if r['role']=='pilot'):return 'waiting_for_pilot_group'
    return None


def mark(p,data,site,value):
    data['sites'][site]['status']=value;data['sites'][site]['at']=dt.datetime.now(dt.timezone.utc).isoformat()
    if value=='failed':data['halted']=True
    save(p,data)


def summary(c,metadata):
    root,_,_,digest=settings(c);require(HEX.fullmatch(metadata),'Metadata SHA-256 required')
    with ui.exclusive(root/'rollout.lock'):
        data=ui.read_json(root/('rollout-'+metadata+'.json'),131072)
        require(data['inventory']==digest,'Rollout inventory changed')
        groups={role:{s:sum(r['role']==role and r['status']==s for r in data['sites'].values()) for s in ('waiting','installing','healthy','failed')} for role in ('pilot','follower')}
        return {**data,'groups':groups,'blocked':data['halted'] or any(r['status'] in ('installing','failed') for r in data['sites'].values())}
