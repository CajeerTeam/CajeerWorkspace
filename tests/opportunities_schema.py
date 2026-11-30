"""Exercise the additive schema-57 -> 58 migration and tenant foreign keys."""
import hashlib
import json
from pathlib import Path
import sqlite3
import unittest

ROOT=Path(__file__).resolve().parents[1]

class OpportunitySchema(unittest.TestCase):
    def test_upgrade_and_scope(self):
        db=sqlite3.connect(':memory:')
        self.addCleanup(db.close)
        db.execute('PRAGMA foreign_keys=ON')
        for p in sorted((ROOT/'database').glob('*.sql')):
            if p.stem=='058': break
            db.executescript(p.read_text())
        db.executescript("""
            INSERT INTO users(id,email,name,role,password_hash) VALUES(1,'owner@example.test','Owner','owner','hash');
            INSERT INTO organizations(id,name) VALUES(2,'Other');
            INSERT INTO organization_members VALUES(1,1,'owner'),(2,1,'owner');
            INSERT INTO projects(id,title,kind,organization_id) VALUES(1,'Client','client',1),(2,'Other','client',2);
            INSERT INTO counterparties(id,organization_id,name) VALUES(1,1,'Client'),(2,2,'Other');
            INSERT INTO counterparty_contacts(id,organization_id,counterparty_id,name,email) VALUES(1,1,1,'Alice','alice@example.test'),(2,2,2,'Bob','bob@example.test');
            INSERT INTO market_topics(id,source_key,remote_id,url,title,feed_hash,replies,published_at,changed_at) VALUES(1,'spigot',71,'https://spigotmc.ru/threads/php.71/','PHP job','hash',0,1,1);
            INSERT INTO client_orders(id,organization_id,project_id,counterparty_id,contact_id,title,request_text,client_name,contact_name,contact_email,created_by,created_at) VALUES(1,1,1,1,1,'Order','Brief','Client','Alice','alice@example.test',1,1),(2,2,2,2,2,'Other','Brief','Other','Bob','bob@example.test',1,1);
            INSERT INTO client_offers(id,order_id,revision,scope,currency) VALUES(1,1,1,'Scope','EUR'),(2,2,1,'Scope','EUR');
        """)
        old_tables=[r[0] for r in db.execute("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'")]
        before={t:db.execute(f'SELECT * FROM "{t}" ORDER BY rowid').fetchall() for t in old_tables}
        db.executescript((ROOT/'database/058.sql').read_text())
        self.assertEqual(before,{t:db.execute(f'SELECT * FROM "{t}" ORDER BY rowid').fetchall() for t in old_tables})
        create="INSERT INTO market_opportunities(id,organization_id,topic_id,title,source_url,created_by,responsible_id,reply_due_on,created_at,updated_at) VALUES(?,?,1,'PHP','https://spigotmc.ru/threads/php.71/',1,1,'2027-01-01',1,1)"
        db.execute(create,(1,1))
        db.execute(create,(2,2))
        with self.assertRaises(sqlite3.IntegrityError): db.execute(create,(3,1))
        term="INSERT INTO market_opportunity_terms VALUES(1,?,1,1,'Brief','Scope','EUR',10000,?,'2027-01-01',14)"
        db.execute(term,(1,3000))
        with self.assertRaises(sqlite3.IntegrityError): db.execute(term,(2,10001))
        agreement="INSERT INTO market_opportunity_agreements VALUES(1,1,?, ?, ?,1,1,'confirmed')"
        with self.assertRaises(sqlite3.IntegrityError): db.execute(agreement,(2,1,1))
        with self.assertRaises(sqlite3.IntegrityError): db.execute(agreement,(1,2,1))
        with self.assertRaises(sqlite3.IntegrityError): db.execute(agreement,(1,1,2))
        db.execute(agreement,(1,1,1))
        convert="INSERT INTO market_opportunity_conversions VALUES(1,1,?,?,1,1)"
        with self.assertRaises(sqlite3.IntegrityError): db.execute(convert,(2,2))
        with self.assertRaises(sqlite3.IntegrityError): db.execute(convert,(1,2))
        db.execute(convert,(1,1))
        with self.assertRaises(sqlite3.IntegrityError): db.execute(convert,(1,1))
        with self.assertRaises(sqlite3.IntegrityError): db.execute('DELETE FROM client_offers WHERE id=1')
        self.assertEqual(db.execute('PRAGMA foreign_key_check').fetchall(),[])
        self.assertEqual(db.execute('PRAGMA integrity_check').fetchone(),('ok',))

    def test_frozen_migrations(self):
        freeze=json.loads((ROOT/'database/schema-freeze.json').read_text())
        self.assertGreaterEqual(freeze['schema'],58)
        self.assertEqual(len(freeze['migrations']),freeze['schema']*2)
        for name,digest in freeze['migrations'].items():
            self.assertEqual(hashlib.sha256((ROOT/name).read_bytes()).hexdigest(),digest,name)

if __name__=='__main__': unittest.main()
