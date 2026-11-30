import datetime as dt
import os
from pathlib import Path
import sys
import tempfile
import unittest
from unittest.mock import patch

sys.path.insert(0,str(Path(__file__).resolve().parents[1]/'tools'))
import preview_ci as ci


class FakeAPI:
    def __init__(self):
        self.sha='a'*40
        self.open=True
        self.rows=[]
        self.statuses={}
        self.now=dt.datetime(2026,1,1,12,tzinfo=dt.timezone.utc).timestamp()
    def date(self, offset=0):
        return dt.datetime.fromtimestamp(self.now+offset,dt.timezone.utc).strftime('%Y-%m-%dT%H:%M:%SZ')
    def __call__(self,path,body=None):
        if path=='/pulls/8': return {'number':8,'state':'open' if self.open else 'closed','head':{'sha':self.sha}}
        if path=='/deployments':
            row={**body,'id':len(self.rows)+1,'sha':body['ref'],'created_at':self.date()};self.rows.append(row);self.statuses[row['id']]=[];return row
        if path=='/deployments?per_page=100&page=1': return self.rows
        for row in self.rows:
            base=f'/deployments/{row["id"]}'
            if path==base:return row
            if path==base+'/statuses?per_page=100&page=1':return self.statuses[row['id']]
            if path==base+'/statuses':
                out={**body,'id':len(self.statuses[row['id']])+1,'created_at':self.date()};self.statuses[row['id']].append(out);return out
        raise AssertionError(path)


class PreviewTests(unittest.TestCase):
    def setUp(self):
        self.api=FakeAPI()
        self.temp=tempfile.TemporaryDirectory();self.addCleanup(self.temp.cleanup)
        self.root=Path(self.temp.name);self.script=self.root/'teardown';self.record=self.root/'record'
        self.script.write_text('#!/bin/sh\nprintf "%s %s %s\\n" "$1" "$2" "$3" >> "$(dirname "$0")/record"\n');self.script.chmod(0o700)
    def deploy(self):return ci.start(self.api,8,self.api.sha)
    def success(self,d):ci.status(self.api,d,'success','preview.example.test','https://preview.example.test/p/'+str(d))
    def test_create_and_success(self):
        d=self.deploy();self.success(d);row=self.api.rows[0]
        self.assertEqual(ci.identity(row),(8,self.api.sha));self.assertTrue(row['transient_environment']);self.assertFalse(row['auto_merge']);self.assertEqual(self.api.statuses[d][-1]['environment_url'],'https://preview.example.test/p/1')
    def test_stale_success_denied(self):
        d=self.deploy();self.api.sha='b'*40
        with self.assertRaises(ValueError):self.success(d)
        self.assertEqual(self.api.statuses[d],[])
    def test_url_policy(self):
        d=self.deploy()
        for url in ('http://preview.example.test/a','https://preview.example.test.evil.test/a','https://user@preview.example.test/a','https://preview.example.test/a?token=x','https://preview.example.test:443/a'):
            with self.assertRaises(ValueError):ci.status(self.api,d,'success','preview.example.test',url)
    def test_expired_cleanup_idempotent(self):
        d=self.deploy();self.success(d)
        self.assertEqual(ci.cleanup(self.api,1,self.script,self.api.now+3600)['retired'],1)
        self.assertEqual(self.api.statuses[d][-1]['state'],'inactive')
        self.assertEqual(self.api.statuses[d][-1]['description'],'Workspace preview retired: ttl_expired')
        self.assertEqual(ci.cleanup(self.api,1,self.script,self.api.now+3601)['retired'],0)
        self.assertEqual(self.record.read_text(),f'{d} 8 {self.api.sha}\n')
    def test_closed_pr_cleanup(self):
        d=self.deploy();self.api.open=False
        self.assertEqual(ci.cleanup(self.api,2,self.script,self.api.now)['retired'],1)
        self.assertEqual(self.api.statuses[d][-1]['state'],'inactive')
        self.assertEqual(self.api.statuses[d][-1]['description'],'Workspace preview retired: pr_closed')
    def test_new_sha_old_resource_only(self):
        first=self.deploy();self.api.sha='b'*40;second=self.deploy()
        self.assertEqual(ci.cleanup(self.api,2,self.script,self.api.now),{'retired':1,'failed':0,'kept':1})
        self.assertEqual(self.record.read_text(),f'{first} 8 '+('a'*40)+'\n');self.assertEqual(self.api.statuses[second],[]);self.assertEqual(self.api.statuses[first][-1]['description'],'Workspace preview retired: sha_changed')
    def test_failed_cleanup_not_marked_inactive(self):
        d=self.deploy();self.script.write_text('#!/bin/sh\nexit 9\n');self.api.open=False
        self.assertEqual(ci.cleanup(self.api,2,self.script,self.api.now)['failed'],1);self.assertEqual(self.api.statuses[d],[])
    def test_non_preview_not_touched(self):
        d=self.deploy();self.api.rows[0]['environment']='production';self.api.open=False
        self.assertEqual(ci.cleanup(self.api,2,self.script,self.api.now)['retired'],0);self.assertFalse(self.record.exists())
    def test_inactive_cannot_be_reopened(self):
        d=self.deploy();ci.cleanup(self.api,1,self.script,self.api.now+3600)
        with self.assertRaises(ValueError):self.success(d)

if __name__=='__main__':unittest.main()
