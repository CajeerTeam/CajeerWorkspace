import sqlite3
import unittest
from pathlib import Path
ROOT = Path(__file__).resolve().parents[1]

class MarketAssistantSchema(unittest.TestCase):
    def setUp(self):
        self.db = sqlite3.connect(':memory:')
        self.addCleanup(self.db.close)
        self.db.execute('PRAGMA foreign_keys=ON')
        for p in sorted((ROOT/'database').glob('*.sql')):
            if int(p.stem)<62: self.db.executescript(p.read_text())
        d=self.db
        d.execute("INSERT INTO users(id,email,name,role,password_hash) VALUES(1,'owner@example.test','Owner','owner','fixture'),(2,'other@example.test','Other','developer','fixture')")
        d.execute("INSERT INTO organizations(id,name) VALUES(2,'Other')")
        d.execute("INSERT INTO organization_members VALUES(1,1,'owner'),(1,2,'developer'),(2,2,'owner')")
        d.execute("INSERT INTO projects(id,title,kind,organization_id) VALUES(1,'First','internal',1),(2,'Second','internal',2)")
        d.execute("INSERT INTO market_topics(id,source_key,remote_id,url,title,feed_hash,replies,published_at,changed_at) VALUES(1,'spigot',17,'https://spigotmc.ru/threads/17/','Task',?,0,1,1)",('a'*64,))
        d.execute("INSERT INTO market_subscriptions(organization_id,user_id,source_key) VALUES(1,1,'spigot'),(1,2,'spigot'),(2,2,'spigot')")
        d.execute("INSERT INTO market_follows(organization_id,user_id,source_key,topic_id) VALUES(1,1,'spigot',1),(1,2,'spigot',1),(2,2,'spigot',1)")
        before=d.execute('SELECT * FROM market_follows').fetchall()
        d.executescript((ROOT/'database/062.sql').read_text())
        self.assertEqual(before,d.execute('SELECT * FROM market_follows').fetchall())
    def test_isolation_and_retention(self):
        d=self.db
        grant='INSERT INTO market_excerpt_permissions VALUES(?,?,?,?,?,?)'
        d.execute(grant,(1,1,1,1,7,10))
        for args in [(1,2,1,2,7,10),(1,2,1,1,0,10),(2,1,1,2,7,10)]:
            with self.assertRaises(sqlite3.IntegrityError): d.execute(grant,args)
        d.execute(grant,(2,2,1,2,1,10))
        insert='INSERT INTO market_excerpts VALUES(?,?,?,?,?,?,?,?)'
        d.execute(insert,(1,1,1,15,'a'*64,10,20,'old'))
        d.execute(insert,(1,1,1,15,'b'*64,12,22,'new'))
        d.execute(insert,(2,2,1,15,'a'*64,10,20,'other'))
        for args in [(1,2,1,15,'a'*64,10,20,'not allowed'),(1,1,1,15,'c'*64,20,20,'expired'),(1,1,1,15,'c'*64,20,21,'x'*501)]:
            with self.assertRaises(sqlite3.IntegrityError): d.execute(insert,args)
        d.execute('DELETE FROM market_excerpts WHERE expires_at<=?',(20,))
        self.assertEqual(d.execute('SELECT excerpt FROM market_excerpts').fetchall(),[('new',)])
        d.execute('DELETE FROM market_follows WHERE organization_id=1 AND user_id=1 AND topic_id=1')
        self.assertEqual(d.execute('SELECT COUNT(*) FROM market_excerpts').fetchone()[0],0)
        self.assertEqual(d.execute('SELECT organization_id,user_id FROM market_excerpt_permissions').fetchall(),[(2,2)])
        self.assertEqual(d.execute('PRAGMA foreign_key_check').fetchall(),[])
        self.assertEqual(d.execute('PRAGMA integrity_check').fetchone()[0],'ok')
if __name__=='__main__': unittest.main()
