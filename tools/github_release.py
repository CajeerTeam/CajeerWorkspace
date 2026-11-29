#!/usr/bin/env python3
"""Publish an admitted Workspace release, without uploading private evidence."""
import argparse
import datetime as dt
import io
import json
import os
from pathlib import Path
import subprocess
import tarfile
import tempfile
import sys
import urllib.request
import urllib.error
import urllib.parse
import re
import zipfile
import update_package
import candidate
import production as prod
import recovery
import release

REPO = 'CajeerTeam/CajeerWorkspace'
API = 'repos/' + REPO
META = 'workspace-release.json'
SIG = META + '.sig'
require = prod.require


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


def github_request(url, method='GET', body=None, content_type='application/json'):
    token=os.environ.get('WORKSPACE_GITHUB_RELEASE_TOKEN','')
    require(token and not any(c.isspace() for c in token), 'Set WORKSPACE_GITHUB_RELEASE_TOKEN on the trusted publisher')
    request=urllib.request.Request(url, data=body, method=method, headers={
        'Authorization':'Bearer '+token,'Accept':'application/vnd.github+json',
        'X-GitHub-Api-Version':'2022-11-28','User-Agent':'CajeerWorkspace-release',
        'Content-Type':content_type})
    opener=urllib.request.build_opener(urllib.request.ProxyHandler({}),NoRedirect())
    try:
        with opener.open(request,timeout=60) as response:
            raw=response.read(4*1024*1024+1)
    except urllib.error.HTTPError as e:
        raise ValueError(f'GitHub HTTP {e.code}; inspect the draft before retrying') from None
    except (urllib.error.URLError,TimeoutError):
        raise ValueError('GitHub network error; inspect the draft before retrying') from None
    require(len(raw)<=4*1024*1024,'Oversized GitHub response')
    return prod.decode(raw)


def api(path, method='GET', data=None):
    return github_request('https://api.github.com/'+API+path,method,
                          None if data is None else recovery.canonical(data))


def upload_asset(rid, path):
    url='https://uploads.github.com/'+API+'/releases/'+str(rid)+'/assets?'+urllib.parse.urlencode({'name':path.name})
    return github_request(url,'POST',path.read_bytes(),'application/octet-stream')


def check_tag(tag, commit, request=api):
    ref = request('/git/ref/tags/' + tag)
    require(ref.get('ref') == 'refs/tags/' + tag and ref.get('object',{}).get('type')=='commit' and ref.get('object',{}).get('sha')==commit,
            'Remote lightweight tag must point to the accepted commit')


def check_source(archive, source, commit):
    require(candidate.command(['git','-C',source,'rev-parse',commit+'^{commit}']).decode().strip()==commit,'Invalid source commit')
    raw = candidate.command(['git','-C',source,'archive','--format=tar',commit])
    payload = candidate.archive_payload(archive,prod.VERSION)
    payload.pop('SHA256SUMS')
    with tarfile.open(fileobj=io.BytesIO(raw),mode='r:') as tar:
        for name, data in payload.items():
            member=tar.getmember(name)
            require(member.isfile() and tar.extractfile(member).read()==data,'Package differs from accepted Git commit: '+name)


def public_metadata(bundle, item, key_sha, channel='stable'):
    archive=bundle/prod.NAME
    m, matrix_hash=prod.matrix(archive)
    runtime=m['runtime']
    return {'format':1,'repository':REPO,'channel':channel,'version':prod.VERSION,'tag':'v'+prod.VERSION,
            'commit':item['summary']['ci_commit'],'schema':item['schema'],
            'supported_from':[{'version':prod.PREVIOUS,'schema':candidate.OLD_SCHEMA,'archive_sha256':item['previous_sha256']}],
            'runtime':{'php_min':runtime['php_min'],'php_max_exclusive':'9.0','architecture':runtime['architecture'],
                       'sqlite_min':runtime['sqlite_min'],'postgres_min':runtime['postgres_min'],
                       'python_min':runtime['python_min'],'extensions':['pdo','curl','session','openssl']},
            'package':{'name':prod.NAME,'size':archive.stat().st_size,'sha256':item['archive_sha256'],
                       'signature_sha256':recovery.digest(bundle/(prod.NAME+'.sig'))},
            'matrix_sha256':matrix_hash,'acceptance_sha256':recovery.digest(bundle/'acceptance.json'),
            'release_key_sha256':key_sha,'accepted_at':prod.timestamp(item['summary']['checked_at']).astimezone(dt.timezone.utc).isoformat()}


def verify_public(folder, public_key, pin, commit, channel='stable'):
    """Verify only public assets, using an independently pinned publisher key and commit."""
    folder = recovery.private_dir(folder)
    names = {prod.NAME, prod.NAME+'.sig', META, SIG}
    require({p.name for p in folder.iterdir()} == names, 'Unexpected or missing public assets')
    require(re.fullmatch(r'[a-f0-9]{40}', commit) and channel in ('stable','preview'), 'Invalid expected commit or channel')
    raw=prod.read(folder/META,65536); sig=prod.read(folder/SIG,16384)
    # Snapshot exact bytes before verifying; never extract or execute the downloaded archive.
    with tempfile.TemporaryDirectory(prefix='workspace-public-verify-') as d:
        stage=Path(d)
        for name in names:
            recovery.write(stage/name, raw if name==META else sig if name==SIG else prod.read(folder/name,16384 if name.endswith('.sig') else release.MAX_TOTAL))
        key=stage/'trusted.pem'; recovery.write(key,prod.read(public_key,16384))
        candidate.verify_signature(stage/META,stage/SIG,key,pin)
        m=prod.decode(raw)
        require(raw==recovery.canonical(m),'Noncanonical release metadata')
        prod.exact(m,('format','repository','channel','version','tag','commit','schema','supported_from','runtime','package','matrix_sha256','acceptance_sha256','release_key_sha256','accepted_at'))
        require(type(m['format']) is int and m['format']==1 and m['repository']==REPO and m['channel']==channel and m['version']==prod.VERSION and m['tag']=='v'+prod.VERSION and m['commit']==commit and type(m['schema']) is int and m['schema']==candidate.SCHEMA and m['release_key_sha256']==pin,'Unexpected public release identity')
        prod.digest(m['matrix_sha256']);prod.digest(m['acceptance_sha256']);prod.timestamp(m['accepted_at'])
        require(isinstance(m['supported_from'],list) and len(m['supported_from'])==1,'Unexpected predecessors')
        previous=prod.exact(m['supported_from'][0],('version','schema','archive_sha256'))
        require(previous['version']==prod.PREVIOUS and type(previous['schema']) is int and previous['schema']==candidate.OLD_SCHEMA,'Unexpected predecessor')
        prod.digest(previous['archive_sha256'])
        package=prod.exact(m['package'],('name','size','sha256','signature_sha256'))
        require(package['name']==prod.NAME and type(package['size']) is int and 0<package['size']<=release.MAX_TOTAL,'Invalid package description')
        prod.digest(package['sha256']);prod.digest(package['signature_sha256'])
        runtime=prod.exact(m['runtime'],('php_min','php_max_exclusive','architecture','sqlite_min','postgres_min','python_min','extensions'))
        require(runtime['php_max_exclusive']=='9.0' and runtime['extensions']==['pdo','curl','session','openssl'],'Unexpected runtime requirements')
        update_package.package_check(stage,m,raw,sig,key)
        # Also enforce the exact current release inventory and frozen migration manifest.
        candidate.archive_payload(stage/prod.NAME,prod.VERSION)
    return {'status':'public_signature_verified','version':prod.VERSION,'channel':channel,'commit':commit,'archive_sha256':package['sha256'],'acceptance_sha256':m['acceptance_sha256'],'previous_sha256':previous['archive_sha256']}


def stage_public(bundle, registry, pin, private, source, public, channel):
    require(channel in ('stable','preview'),'Unknown release channel')
    bundle=recovery.private_dir(bundle)
    with tempfile.TemporaryDirectory(prefix='workspace-github-') as d:
        stage=Path(d)
        names={'acceptance.json',*prod.REPORTS,*(r+'.sig' for r in prod.ROLES),prod.NAME,prod.NAME+'.sha256',prod.NAME+'.sig','release.sig'}
        require({p.name for p in bundle.iterdir()}==names,'Unexpected bundle files')
        for n in names: recovery.write(stage/n,prod.read(bundle/n,release.MAX_TOTAL if n==prod.NAME else prod.MAX_JSON))
        item=prod.verify(stage,registry,pin);prod.fresh(item)
        entries,keys=prod.trust(registry,pin)
        meta=public_metadata(stage,item,entries['release']['sha256'],channel)
        check_source(stage/prod.NAME,source,meta['commit'])
        for n in (prod.NAME,prod.NAME+'.sig'): recovery.write(public/n,(stage/n).read_bytes())
        recovery.write(public/META,recovery.canonical(meta))
        prod.sign_file(public/META,private,public/SIG)
        verify_public(public,keys['release'],entries['release']['sha256'],meta['commit'],channel)
        prod.fresh(item)
        return item,meta


def export_public(bundle, registry, pin, private, source, output, channel='stable'):
    """Export the same four signed assets as GitHub publication, without a network call."""
    output=Path(output)
    require(output.is_absolute() and not output.exists() and not output.is_symlink(),'New absolute output directory required')
    parent=recovery.private_dir(output.parent)
    with tempfile.TemporaryDirectory(prefix='.public-release-',dir=parent) as d:
        stage=Path(d)
        _,meta=stage_public(bundle,registry,pin,private,source,stage,channel)
        recovery.fsync_dir(stage)
        output.mkdir(mode=0o700);os.replace(stage,output);recovery.fsync_dir(parent)
    return {'status':'public_exported','version':prod.VERSION,'channel':channel,'commit':meta['commit'],'archive_sha256':meta['package']['sha256']}


def check_assets(row, tag, paths, draft=True, preview=False):
    require(row.get('tag_name')==tag and row.get('draft') is draft and row.get('prerelease') is preview,'Unexpected release state')
    assets=row.get('assets',[])
    require(len(assets)==len(paths) and {a.get('name') for a in assets}=={p.name for p in paths},'Unexpected release assets')
    expected={p.name:p for p in paths}
    for a in assets:
        p=expected[a['name']]
        require(a.get('state')=='uploaded' and a.get('size')==p.stat().st_size and a.get('digest')=='sha256:'+recovery.digest(p),'GitHub asset digest or size mismatch: '+p.name)


def publish(bundle, registry, pin, private, source, request=api, upload=upload_asset, channel='stable'):
    require(channel in ('stable','preview'),'Unknown release channel')
    preview=channel=='preview'
    with tempfile.TemporaryDirectory(prefix='workspace-github-') as d:
        public=Path(d)
        item,meta=stage_public(bundle,registry,pin,private,source,public,channel)
        paths=[public/n for n in (prod.NAME,prod.NAME+'.sig',META,SIG)]
        tag=meta['tag'];check_tag(tag,meta['commit'],request)
        # Fail closed on existing drafts or releases; no overwrite or replacement.
        for page in range(1,11):
            rows=request('/releases?per_page=100&page='+str(page))
            require(isinstance(rows,list) and not any(r.get('tag_name')==tag for r in rows),'Release or draft already exists for tag')
            if len(rows)<100: break
        else: raise ValueError('Release inventory too large to safely check for duplicates')
        row=request('/releases','POST',{'tag_name':tag,'target_commitish':meta['commit'],'name':'CajeerWorkspace '+prod.VERSION,'body':'Signed Workspace distribution. Verify workspace-release.json before use.','draft':True,'prerelease':preview})
        rid=row.get('id');require(type(rid) is int and rid>0 and row.get('draft') is True and row.get('tag_name')==tag,'Draft not created')
        for path in paths:
            asset=upload(rid,path)
            require(asset.get('name')==path.name and asset.get('state')=='uploaded','Asset upload not confirmed: '+path.name)
        check_assets(request('/releases/'+str(rid)),tag,paths,preview=preview)
        check_tag(tag,meta['commit'],request)
        prod.fresh(item)
        row=request('/releases/'+str(rid),'PATCH',{'draft':False,'prerelease':preview,'make_latest':'false' if preview else 'true'})
        check_assets(row,tag,paths,False,preview)
        check_tag(tag,meta['commit'],request)
        return {'status':'published','version':prod.VERSION,'release_id':rid,'commit':meta['commit'],'archive_sha256':meta['package']['sha256']}


def main():
    p=argparse.ArgumentParser(description=__doc__)
    p.add_argument('--verify-public',type=Path,help='Verify an exported public directory without private evidence')
    p.add_argument('--public-key',type=Path);p.add_argument('--key-sha256');p.add_argument('--commit')
    p.add_argument('--export',type=Path,help='Export four signed public assets without network publication')
    for name in ('bundle','trust','private-key','source'):p.add_argument('--'+name,type=Path)
    p.add_argument('--trust-sha256');p.add_argument('--channel',choices=['stable','preview'],default='stable')
    a=p.parse_args();os.umask(0o077)
    try:
        if a.verify_public:
            require(not any((a.export,a.bundle,a.trust,a.private_key,a.source,a.trust_sha256)) and all((a.public_key,a.key_sha256,a.commit)),'Public verification requires only public key, pin and expected commit')
            result=verify_public(a.verify_public,a.public_key,a.key_sha256,a.commit,a.channel)
        else:
            require(all((a.bundle,a.trust,a.trust_sha256,a.private_key,a.source)) and not any((a.public_key,a.key_sha256,a.commit)),'Publication/export requires bundle, trust, trust pin, release key and source')
            args=(a.bundle,a.trust,a.trust_sha256,a.private_key,a.source)
            result=export_public(*args,a.export,channel=a.channel) if a.export else publish(*args,channel=a.channel)
        print(json.dumps(result))
    except (ValueError,OSError,KeyError,TypeError,AttributeError,RuntimeError,subprocess.SubprocessError,tarfile.TarError,zipfile.BadZipFile) as e:
        print('Publication failed: '+str(e),file=sys.stderr);return 1
    return 0

if __name__=='__main__':sys.exit(main())
