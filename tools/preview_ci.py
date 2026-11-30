#!/usr/bin/env python3
"""Publish transient PR deployments and reconcile actual teardown from trusted CI.

Run only in the repository's trusted CI job, never in a fork's untrusted code context.
"""
import argparse
import datetime as dt
import json
import os
import re
import subprocess
import sys
import urllib.error
import urllib.parse
import urllib.request
from pathlib import Path

SHA = re.compile(r'[a-f0-9]{40}')
ENV = re.compile(r'workspace-preview-pr-([1-9][0-9]{0,18})')
HOST = re.compile(r'(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?')


def require(ok, message):
    if not ok:
        raise ValueError(message)


def timestamp(value):
    require(isinstance(value, str) and re.fullmatch(r'\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z', value), 'Invalid deployment timestamp')
    return dt.datetime.strptime(value, '%Y-%m-%dT%H:%M:%SZ').replace(tzinfo=dt.timezone.utc).timestamp()


def url_ok(url, host):
    if not isinstance(url, str) or len(url) > 2048 or not HOST.fullmatch(host) or re.search(r'[\x00-\x20\x7f\\]', url):
        return False
    try:
        p = urllib.parse.urlsplit(url)
        return p.scheme == 'https' and p.netloc.lower() == host and not p.query and not p.fragment and '?' not in url and '#' not in url
    except ValueError:
        return False


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


class API:
    def __init__(self):
        repo = os.environ.get('GITHUB_REPOSITORY', '')
        self.token = os.environ.get('GH_TOKEN') or os.environ.get('GITHUB_TOKEN') or ''
        require(re.fullmatch(r'[A-Za-z0-9-]+/[A-Za-z0-9_.-]+', repo) and repo.split('/')[1] not in ('.', '..'), 'Invalid GITHUB_REPOSITORY')
        require(re.fullmatch(r'[A-Za-z0-9._~+/-]{10,4096}', self.token), 'Set CI token with deployments: write and pull-requests: read')
        self.base = 'https://api.github.com/repos/' + repo
        self.opener = urllib.request.build_opener(NoRedirect())

    def __call__(self, path, body=None):
        require(re.fullmatch(r'/[A-Za-z0-9_/?=&%-]+', path), 'Invalid API route')
        data = json.dumps(body).encode() if body is not None else None
        req = urllib.request.Request(self.base+path, data, headers={'Authorization': 'Bearer '+self.token, 'Accept': 'application/vnd.github+json', 'X-GitHub-Api-Version': '2026-03-10', 'Content-Type': 'application/json', 'User-Agent': 'CajeerWorkspace-preview-ci'})
        try:
            with self.opener.open(req, timeout=20) as r:
                payload = r.read(8*1024*1024+1)
                require(len(payload)<=8*1024*1024, 'API response exceeds limit')
                return json.loads(payload)
        except urllib.error.HTTPError as e:
            raise ValueError(f'GitHub API HTTP {e.code}') from None
        except urllib.error.URLError:
            raise ValueError('GitHub API transport failed') from None


def pr_current(api, pr, sha):
    row = api(f'/pulls/{pr}')
    return row.get('number') == pr and row.get('state') == 'open' and row.get('head', {}).get('sha') == sha


def identity(row):
    m = ENV.fullmatch(row.get('environment', ''))
    require(m and type(row.get('id')) is int and row['id'] > 0 and SHA.fullmatch(row.get('sha', '')) and row.get('transient_environment') is True and row.get('production_environment') is False, 'Not a managed transient preview deployment')
    return int(m[1]), row['sha']


def start(api, pr, sha):
    require(pr > 0 and SHA.fullmatch(sha) and pr_current(api, pr, sha), 'PR is closed or SHA is no longer current')
    row = api('/deployments', {'ref': sha, 'task': 'deploy', 'environment': f'workspace-preview-pr-{pr}', 'auto_merge': False, 'required_contexts': [], 'transient_environment': True, 'production_environment': False, 'description': 'CajeerWorkspace transient CI preview'})
    require(identity(row) == (pr, sha), 'Deployment identity mismatch')
    return row['id']


def status(api, deployment, state, host=None, url=None):
    row = api(f'/deployments/{deployment}')
    pr, sha = identity(row)
    require(row['id'] == deployment, 'Deployment ID mismatch')
    require(state in ('queued', 'in_progress', 'success', 'failure', 'error'), 'Invalid CI status')
    statuses = api(f'/deployments/{deployment}/statuses?per_page=100&page=1')
    require(isinstance(statuses, list) and len(statuses)<=100, 'Invalid status list')
    require(not statuses or max(statuses, key=lambda x:(timestamp(x['created_at']), x['id']))['state'] != 'inactive', 'Deployment already retired')
    body = {'state': state, 'environment': row['environment'], 'auto_inactive': False}
    if state == 'success':
        require(pr_current(api, pr, sha), 'PR is closed or SHA is no longer current; clean up this resource')
        require(host and url_ok(url, host), 'Preview URL must be HTTPS on the configured host, without credentials or query')
        body['environment_url'] = url
    else:
        require(url is None, 'URL allowed only for success')
    api(f'/deployments/{deployment}/statuses', body)


def cleanup(api, ttl, teardown, now=None):
    """Teardown executable receives immutable deployment ID, PR, SHA; must be idempotent.
    No remote command or URL is executed. Failed cleanup remains visible and retriable.
    """
    require(1 <= ttl <= 168, 'TTL must be 1–168 hours')
    script = Path(teardown).resolve(strict=True)
    require(script.is_file() and os.access(script, os.X_OK), 'Use a trusted executable teardown script')
    now = dt.datetime.now(dt.timezone.utc).timestamp() if now is None else now
    counts = {'retired': 0, 'failed': 0, 'kept': 0}
    seen = set()
    for page in range(1, 101):
        rows = api(f'/deployments?per_page=100&page={page}')
        require(isinstance(rows, list) and len(rows)<=100, 'Invalid deployment list')
        for row in rows:
            if not isinstance(row, dict) or not ENV.fullmatch(row.get('environment', '')):
                continue
            pr, sha = identity(row)
            ident = row['id']
            if ident in seen:
                continue
            seen.add(ident)
            try:
                statuses = api(f'/deployments/{ident}/statuses?per_page=100&page=1')
                require(isinstance(statuses, list) and len(statuses)<=100, 'Invalid status list')
                if statuses and max(statuses, key=lambda x:(timestamp(x['created_at']), x['id']))['state'] == 'inactive':
                    continue
                if timestamp(row['created_at']) + ttl*3600 <= now:
                    reason = 'ttl_expired'
                else:
                    pull = api(f'/pulls/{pr}')
                    require(pull.get('number') == pr and pull.get('state') in ('open', 'closed') and SHA.fullmatch(pull.get('head', {}).get('sha', '')), 'Invalid PR identity')
                    if pull['state'] == 'closed':
                        reason = 'pr_closed'
                    elif pull['head']['sha'] != sha:
                        reason = 'sha_changed'
                    else:
                        counts['kept'] += 1
                        continue
                # The provider must delete the resource specific to this ID, never the entire PR environment.
                env = {k:v for k,v in os.environ.items() if k not in ('GH_TOKEN','GITHUB_TOKEN')}
                result = subprocess.run([str(script), str(ident), str(pr), sha], env=env, timeout=300, check=False, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
                require(result.returncode == 0, 'Provider teardown failed')
                api(f'/deployments/{ident}/statuses', {'state':'inactive','environment':row['environment'],'auto_inactive':False,'description':'Workspace preview retired: '+reason})
                counts['retired'] += 1
            except (ValueError, KeyError, TypeError, OSError, subprocess.SubprocessError):
                counts['failed'] += 1
        if len(rows)<100:
            return counts
    raise ValueError('Deployment enumeration exceeded 100 pages; cleanup incomplete')


def main():
    p = argparse.ArgumentParser(description=__doc__)
    sub = p.add_subparsers(dest='command', required=True)
    s = sub.add_parser('start'); s.add_argument('--pr', type=int, required=True); s.add_argument('--sha', required=True)
    s = sub.add_parser('status'); s.add_argument('--deployment', type=int, required=True); s.add_argument('--state', choices=['queued','in_progress','success','failure','error'], required=True); s.add_argument('--host'); s.add_argument('--url')
    s = sub.add_parser('cleanup'); s.add_argument('--ttl-hours', type=int, required=True); s.add_argument('--teardown', required=True)
    a = p.parse_args()
    try:
        api = API()
        if a.command == 'start': print(start(api, a.pr, a.sha))
        elif a.command == 'status': status(api, a.deployment, a.state, a.host, a.url)
        else:
            result = cleanup(api, a.ttl_hours, a.teardown); print(json.dumps(result)); return int(result['failed']>0)
        return 0
    except (ValueError, KeyError, TypeError, OSError) as exc:
        # Never echo HTTP response bodies or tokens.
        print('Preview CI: '+(str(exc) if type(exc) is ValueError else 'Invalid response or local runtime failure'), file=sys.stderr)
        return 1


if __name__ == '__main__':
    sys.exit(main())
