"""Kill an actual PHP worker process after its durable GitHub queue claim."""
import json
import os
from pathlib import Path
import subprocess
import tempfile
import select
from web_e2e import ROOT, PHP

with tempfile.TemporaryDirectory(prefix='cw-worker-rc-') as tmp:
    env={k:v for k,v in os.environ.items() if not k.startswith('WORKSPACE_')}
    env.update(WORKSPACE_DB='sqlite',WORKSPACE_DATA=tmp,WORKSPACE_RC_DISPOSABLE='1')
    subprocess.run([PHP,'tests/rc_seed.php'],cwd=ROOT,env=env,check=True,stdout=subprocess.DEVNULL)
    with subprocess.Popen([PHP,'tests/rc_worker.php','claim'],cwd=ROOT,env=env,stdout=subprocess.PIPE,text=True) as worker:
        try:
            assert select.select([worker.stdout],[],[],20)[0], 'Worker did not acquire lease'
            claim=json.loads(worker.stdout.readline());assert claim['state']=='running'
            worker.kill();worker.wait(timeout=10);assert worker.returncode<0
        finally:
            if worker.poll() is None:worker.kill()
    subprocess.run([PHP,'tests/rc_worker.php','recover'],cwd=ROOT,env=env,input=json.dumps(claim),text=True,check=True)
