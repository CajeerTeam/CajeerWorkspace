"""Regression coverage for the public RSS and XenForo thread worker. No network required."""
from pathlib import Path
import sys
import unittest
from urllib.error import HTTPError

sys.path.insert(0,str(Path(__file__).resolve().parents[1]/'tools'))
import market_watch as watch

URL='https://spigotmc.ru/threads/order.17/'
FEED='https://spigotmc.ru/forums/poisk-sotrudnikov-ili-frilanserov.108/index.rss'
XML='<rss xmlns:c="http://purl.org/rss/1.0/modules/content/" xmlns:s="http://purl.org/rss/1.0/modules/slash/"><channel><title>Jobs</title><item><title>Заказ PHP</title><link>'+URL+'</link><pubDate>Sun, 29 Nov 2026 10:00:00 GMT</pubDate><c:encoded><![CDATA[<div>One <a href="/terms">offer</a></div>]]></c:encoded><s:comments>3</s:comments></item></channel></rss>'


def html(post, body, pages=0, author='Author'):
    nav=f'<nav class="pageNav"><a href="{URL}page-{pages}">{pages}</a></nav>' if pages else ''
    return (f'<h1 class="p-title-value">Open · Title</h1>{nav}<article class="message--post" data-content="post-{post}">'
            f'<header>{author}</header><article class="message-body"><div class="bbWrapper">{body}</div></article></article>')


class MarketTests(unittest.TestCase):
    def test_feed_and_changes(self):
        item=watch.feed_items(XML,'spigot')[0]
        self.assertEqual((item['id'],item['replies'],item['title']),(17,3,'Заказ PHP'))
        self.assertNotEqual(item['hash'],watch.feed_items(XML.replace('/terms','/terms2'),'spigot')[0]['hash'])
        self.assertEqual(item['hash'],watch.feed_items(XML.replace('One ','One   '),'spigot')[0]['hash'])
        for xml in ('<html/>','<!DOCTYPE rss>'+XML,XML.replace('spigotmc.ru','example.org'),XML.replace('/order.17/','/order.17/?q=x')):
            with self.assertRaises(ValueError):watch.feed_items(xml,'spigot')

    def test_first_last_and_rotating_middle(self):
        calls=[]
        def read(job,url,conditional):
            self.assertFalse(conditional)
            calls.append(url)
            pages={URL:html(11,'First',8),URL+'page-8':html(80,'Latest'),URL+'page-3':html(33,'Earlier')}
            return pages[url],{}
        result=watch.observe(dict(url=URL,source='spigot',remote=17,middle=3),read)
        self.assertEqual(calls,[URL,URL+'page-8',URL+'page-3'])
        self.assertEqual((result['last'],result['sample'],set(result['posts'])),(8,3,{'11','80','33'}))
        def digest(value,author):
            p=watch.ThreadPage(URL,17);p.feed(html(11,value,author=author));p.close()
            return p.result()[1]['11']
        self.assertEqual(digest('A','Name'),digest('A','Changed'))
        self.assertNotEqual(digest('A','Name'),digest('B','Name'))

    def test_operator_section(self):
        host = 'jobs.example.org'
        path = '/forums/jobs.25/'
        key = 'xf_' + watch.sha256((host + path).encode()).hexdigest()[:24]
        self.addCleanup(watch.SITES.pop, key, None)
        job = dict(source=key, host=host, feed_path=path + 'index.rss')
        watch.register_site(job)
        self.assertEqual(watch.feed_items(XML.replace('spigotmc.ru', host), key)[0]['id'], 17)
        with self.assertRaises(ValueError):
            watch.register_site(dict(job, host='another.example.org'))
        with self.assertRaises(ValueError):
            watch.register_site(dict(job, source='xf_missing', feed_path='/private/index.rss'))

    def test_transport_states(self):
        job=dict(url=FEED,source='spigot',remote=0,etag='"a"',modified='')
        def response(code):
            def call(*args):raise HTTPError(FEED,code,'',{'Retry-After':'1800'},None)
            return call
        self.assertEqual(watch.observe(job,response(304)),{'status':'same'})
        err=watch.observe(job,response(429))
        self.assertEqual((err['status'],err['retry'],err['site_pause']),('error',1800,True))
        self.assertEqual(watch.observe(job,lambda *args:('<html>sign in</html>',{}))['status'],'error')
        for url in (URL.replace('spigotmc.ru','example.com'),URL.replace('17','18'),URL+'?redirect=1'):
            with self.assertRaises(ValueError):watch.checked_url(url,'spigot',17,True)


if __name__=='__main__':
    unittest.main()
