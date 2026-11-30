"""Exercise the shared gate and the real scheduler control flow with simulated installer/hooks."""
import copy
import datetime as dt
import sys
import unittest
from pathlib import Path
from unittest.mock import patch
import runpy
ROOT=Path(__file__).resolve().parents[1]
sys.path.insert(0,str(ROOT/'tools'))
Base=runpy.run_path(str(ROOT/'tests/update_schedule.py'))['ScheduleTests']
import update_schedule as s
import update_rollout as g
import update_fleet as fleet

class GroupTests(Base):
    # Only new cases are selected by the suite below; the original suite runs separately.
    def group(self):
        root=self.state/'group';root.mkdir(mode=0o700)
        inventory=root/'inventory.json';s.ui.atomic_json(inventory,{'format':1,'sites':{'a':'pilot','b':'pilot','c':'follower','d':'follower'}})
        self.c['rollout']={'inventory':str(inventory),'site':'a'}
        self.start_patches()
        return root
    def select(self,site,role):
        self.c['role']=role;self.c['rollout']['site']=site;self.st=s.default_state();self.st['enabled']=True
    def journal(self): return g.load(self.c,self.i)
    def test_group_all_pilots_and_signed_gate(self):
        self.group();self.select('c','follower');self.assertEqual(self.run_tick(),'waiting_for_pilot_group');self.assertEqual(self.phases,[])
        self.select('a','pilot');self.assertEqual(self.run_tick(),'pilot_healthy')
        with self.assertRaises(ValueError):s.approve(self.state,self.st,self.c,self.key)
        self.select('b','pilot');self.assertEqual(self.run_tick(),'pilot_healthy')
        j={'phase':'completed','id':self.tx,'metadata_sha256':self.i['metadata_sha256'],'package_sha256':self.i['package_sha256'],'target':self.i['version']}
        with patch.object(s,'active_journal',return_value=j),patch.object(s.ui,'current',return_value=self.i['version']):
            self.assertEqual(s.approve(self.state,self.st,self.c,self.key)['status'],'pilot_approved')
        self.select('c','follower');self.assertEqual(self.run_tick(),'updated');self.assertEqual(self.run_tick(),'rollout_already_healthy')
        report=g.summary(self.c,self.i['metadata_sha256']);self.assertEqual(report['groups']['pilot']['healthy'],2);self.assertEqual(report['groups']['follower']['healthy'],1)
    def test_group_failure_blocks_other_pilot_and_followers(self):
        self.group()
        with patch.object(s.ui,'install',side_effect=ValueError('failed install')):self.assertEqual(self.run_tick(),'recovery_required')
        self.select('b','pilot');self.assertEqual(self.run_tick(),'rollout_halted');self.select('c','follower');self.assertEqual(self.run_tick(),'rollout_halted')
        self.assertTrue(g.summary(self.c,self.i['metadata_sha256'])['blocked'])
    def test_group_interrupted_and_exact_identity(self):
        root=self.group();p,site,data=self.journal();g.mark(p,data,site,'installing')
        self.select('b','pilot');self.assertEqual(self.run_tick(),'rollout_halted')
        with self.assertRaises(ValueError):g.load(self.c,{**self.i,'package_sha256':'0'*64})
        new={**self.i,'metadata_sha256':'0'*64};self.assertIsNone(g.status(g.load(self.c,new)[2],'b'))
        with s.ui.exclusive(root/'rollout.lock'):self.assertEqual(self.run_tick(),'rollout_busy')
    def test_group_inventory_changes_and_expired_pilot(self):
        self.group();p,site,data=self.journal();g.mark(p,data,site,'healthy');g.mark(p,data,'b','healthy')
        data['sites']['a']['at']=(dt.datetime.now(dt.timezone.utc)-dt.timedelta(days=8)).isoformat();g.save(p,data)
        self.select('c','follower');self.assertEqual(self.run_tick(),'waiting_for_pilot_group')
        inventory=Path(self.c['rollout']['inventory']);s.ui.atomic_json(inventory,{'format':1,'sites':{'a':'pilot','b':'pilot','c':'follower'}})
        with self.assertRaises(ValueError):g.load(self.c,self.i)
    def test_group_recheck_failure_stops_release(self):
        self.group();self.assertEqual(self.run_tick(),'pilot_healthy');self.select('b','pilot');self.assertEqual(self.run_tick(),'pilot_healthy')
        j={'phase':'completed','id':self.tx,'metadata_sha256':self.i['metadata_sha256'],'package_sha256':self.i['package_sha256'],'target':self.i['version']}
        with patch.object(s,'active_journal',return_value=j),patch.object(s.ui,'current',return_value=self.i['version']):
            self.assertEqual(s.approve(self.state,self.st,self.c,self.key)['status'],'pilot_approved')
            def fail(c,n,i,env=None):
                if n=='health':raise ValueError('recheck failed')
            with patch.object(s,'cli',return_value={'status':'current','release':self.m}),patch.object(s,'hook',side_effect=fail):self.assertEqual(self.run_tick(),'check_failed')
        self.select('c','follower');self.assertEqual(self.run_tick(),'rollout_halted')
        s.ui.atomic_json(self.state/'schedule-config.json',self.c);s.save(self.state,self.st,self.c)
        s.ui.atomic_json(self.state/'report.json',{'installed_version':'1.2.3','trust_pin':'c'*64,'status':'compatible','checked_at':s.stamp(),'release':self.m})
        with patch.object(s.ui,'current',return_value='1.2.3'):
            r=fleet.snapshot(self.state,'c');self.assertEqual(r['status'],'rollout_halted');self.assertNotEqual(r['decision'],'approved')
    def test_group_follower_failure_blocks_next(self):
        self.group();p,site,data=self.journal();g.mark(p,data,'a','healthy');g.mark(p,data,'b','healthy');self.select('c','follower')
        with patch.object(s,'approval',return_value=True),patch.object(s.ui,'install',side_effect=ValueError('failure')): self.assertEqual(self.run_tick(),'recovery_required')
        self.select('d','follower');self.assertEqual(self.run_tick(),'rollout_halted')

if __name__=='__main__':
    suite=unittest.TestSuite(GroupTests(name) for name in unittest.defaultTestLoader.getTestCaseNames(GroupTests) if name.startswith('test_group_'))
    sys.exit(not unittest.TextTestRunner(verbosity=2).run(suite).wasSuccessful())
