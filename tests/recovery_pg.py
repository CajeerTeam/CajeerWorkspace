"""Destructive only to a disposable CI PostgreSQL container explicitly supplied by CI."""
import sqlite3
import runpy
from contextlib import closing
import json
import os
from pathlib import Path
import re
import subprocess
import sys
import tempfile
import time

ROOT=Path(__file__).resolve().parents[1]
sys.path.insert(0,str(ROOT/'tools'))
import recovery

assert os.environ.get('WORKSPACE_RECOVERY_CI')=='1'
assert os.environ.get('PGHOST')=='127.0.0.1' and os.environ.get('PGDATABASE')=='workspace_recovery_src'
assert len(sys.argv)==3 and re.fullmatch(r'[a-f0-9]{12,64}',sys.argv[1]) and sys.argv[2] in ('14','16')
container,major=sys.argv[1:]
assert subprocess.check_output(['docker','inspect','--format','{{.Config.Image}}',container],text=True).strip()=='postgres:'+major
os.umask(0o077);os.environ.update(WORKSPACE_DB='pgsql',WORKSPACE_RECOVERY_OFFLINE='1')


def sql(query):
    return subprocess.check_output(['psql','-X','-v','ON_ERROR_STOP=1','-Atc',query],text=True).strip()


def cli(*args,input=None,ok=True):
    proc=subprocess.run(['php',str(ROOT/'bin/workspace'),*args],input=input,text=True,capture_output=True,timeout=60)
    assert (proc.returncode==0)==ok, (args,proc.returncode)
    return proc.stdout


with tempfile.TemporaryDirectory() as tmp:
    root=Path(tmp)
    assert int(sql('SHOW server_version_num'))//10000==int(major)
    source=root/'source';source.mkdir(mode=0o700)
    data,objects,sqlite_db=runpy.run_path(str(ROOT/'tests/recovery.py'))['seed'](source)
    os.environ.update(WORKSPACE_DB='sqlite',WORKSPACE_OBJECT_DIR=str(objects),WORKSPACE_DATA=str(data))
    with closing(sqlite3.connect(sqlite_db)) as db, db:
        db.execute("UPDATE projects SET title='Committed' WHERE id=1")
        db.execute("CREATE TABLE unknown_data (id INTEGER PRIMARY KEY)")
        db.execute("INSERT INTO unknown_data VALUES(1)")
    cli('postgres:import',str(root/'unknown.sqlite'),ok=False)
    assert sql("SELECT count(*) FROM pg_tables WHERE schemaname='public'")=='0'
    with closing(sqlite3.connect(sqlite_db)) as db, db:
        db.execute('DROP TABLE unknown_data')
        pdf=db.execute('SELECT bytes FROM document_versions WHERE revision=2').fetchone()[0]
        db.execute("UPDATE document_versions SET bytes=? WHERE revision=2",(b'x'*len(pdf),))
    cli('postgres:import',str(root/'corrupt.sqlite'),ok=False)
    assert sql("SELECT count(*) FROM pg_tables WHERE schemaname='public'")=='0', 'failed import must roll back DDL and data'
    with closing(sqlite3.connect(sqlite_db)) as db, db:
        db.execute('UPDATE document_versions SET bytes=? WHERE revision=2',(pdf,))
        for key in ('10','2','Z','a'):
            db.execute("INSERT INTO github_deliveries VALUES(?,?,'ping',1,0)",(key,'a'*64))
    source_snapshot=recovery.sqlite_snapshot(sqlite_db,objects)
    report=json.loads(cli('postgres:import',str(root/'source.sqlite')))
    assert report['backup']['sha256']==recovery.digest(root/'source.sqlite')
    assert recovery.sqlite_snapshot(root/'source.sqlite',objects)==source_snapshot
    os.environ['WORKSPACE_DB']='pgsql'
    data=root/'data';data.mkdir(mode=0o700);os.environ['WORKSPACE_DATA']=str(data)
    before=recovery.pg_snapshot(objects)
    assert set(report['tables'])==set(source_snapshot['tables'])-{'schema_migrations'}
    assert all(before['tables'][table]==digest and digest['rows']==source_snapshot['tables'][table]['rows'] for table,digest in report['tables'].items())
    assert before['objects']==source_snapshot['objects']
    assert [[int(r['organization_id']),r['currency'],int(r['balance'])] for r in before['cash']]==[list(r) for r in source_snapshot['cash']]
    assert [[int(r['organization_id']),r['currency'],int(r['account_id']),int(r['balance'])] for r in before['ledger']]==[list(r) for r in source_snapshot['ledger']]
    assert sql("SELECT string_agg(delivery_id,',' ORDER BY delivery_id COLLATE pg_catalog.\"C\") FROM github_deliveries")=='10,2,Z,a'
    assert sql("INSERT INTO projects(title,kind,organization_id) VALUES('Sequence check','internal',1) RETURNING id").splitlines()[0]=='3'
    # Native PostgreSQL recovery must preserve sequence state beyond MAX(id).
    sql('DELETE FROM projects WHERE id=3')
    # Persist sequence state before simulating an unrelated uncommitted write.
    sql('CHECKPOINT')
    before=recovery.pg_snapshot(objects)
    b=recovery.backup('pgsql',None,objects,root/'backup')
    # Kill the actual DB server during an uncommitted write; wait for recovery.
    env=os.environ.copy();env['PGAPPNAME']='workspace-recovery-crash'
    with subprocess.Popen(['psql','-X','-v','ON_ERROR_STOP=1','-c',"BEGIN; UPDATE projects SET title='UNCOMMITTED' WHERE id=1; SELECT pg_sleep(60); COMMIT"],env=env,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL) as proc:
        try:
            for _ in range(100):
                if sql("SELECT count(*) FROM pg_stat_activity WHERE application_name='workspace-recovery-crash' AND wait_event='PgSleep'")=='1':break
                time.sleep(.1)
            else:raise RuntimeError('transaction never started')
            subprocess.run(['docker','kill','--signal=KILL',container],check=True,timeout=20,stdout=subprocess.DEVNULL)
            subprocess.run(['docker','start',container],check=True,timeout=20,stdout=subprocess.DEVNULL)
            for _ in range(100):
                if subprocess.run(['pg_isready','-q'],check=False).returncode==0:break
                time.sleep(.2)
            else:raise RuntimeError('PostgreSQL did not restart')
            assert proc.wait(timeout=20)!=0
        finally:
            if proc.poll() is None:proc.kill();proc.wait()
    assert recovery.canonical(recovery.pg_snapshot(objects))==recovery.canonical(before)
    # Another database, a new data directory and private object root. No drop/overwrite.
    subprocess.run(['createdb','workspace_recovery_dst'],check=True,timeout=30)
    os.environ['PGDATABASE']='workspace_recovery_dst'
    restored=root/'offsite';result=recovery.restore(root/'backup',b['manifest_sha256'],restored,time.time())
    assert result['scope_and_queue_snapshot_match'] and result['quarantined']
    os.environ.update(WORKSPACE_DATA=str(restored/'data'),WORKSPACE_OBJECT_DIR=str(restored/'objects'))
    assert recovery.pg_snapshot(restored/'objects',restored/'data')==before
    cli('reliability:work','1',ok=False)
    cli('recovery:release-quarantine',b['manifest_sha256'],'--reviewed')
    assert not (restored/'data/recovery.lock').exists()
    assert sql('SELECT title FROM projects WHERE id=1')=='Committed'
    assert sql("INSERT INTO projects(title,kind,organization_id) VALUES('After restore','internal',1) RETURNING id").splitlines()[0]=='4'
    print(json.dumps(result,indent=2))
