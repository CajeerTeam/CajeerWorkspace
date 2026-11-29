"""Regression coverage for the public RSS and XenForo thread worker. No network required."""
from pathlib import Path
import sys
import unittest
from unittest.mock import patch, Mock
import socket
import ssl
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
        self.assertIn('offer',item['text'])
        self.assertEqual(len(watch.search_text(['a'*1000])),500)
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
        self.assertEqual(result['texts'],{'11':'First','80':'Latest','33':'Earlier'})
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

    def test_public_dns_and_pinned_tls(self):
        def addr(ip):
            family = socket.AF_INET6 if ':' in ip else socket.AF_INET
            return (family, socket.SOCK_STREAM, 6, '', (ip, 443, 0, 0) if family == socket.AF_INET6 else (ip, 443))
        public = addr('8.8.8.8')
        for ip in ('127.0.0.1', '10.0.0.1', '169.254.169.254', '100.64.0.1', '224.0.0.1', '::1', 'fc00::1', '::ffff:127.0.0.1'):
            with self.subTest(ip=ip), patch.object(watch.socket, 'getaddrinfo', return_value=[public, addr(ip)]):
                with self.assertRaises(ValueError):
                    watch.public_addresses('jobs.example.org', 443)
        context = Mock(spec=ssl.SSLContext)
        # Construct with a real TLS context; replace only the transport in this test.
        conn = watch.PublicHTTPSConnection('jobs.example.org', timeout=15, context=ssl.create_default_context())
        conn._context = context
        sock = Mock()
        with patch.object(watch.socket, 'getaddrinfo', return_value=[public]) as resolve, patch.object(watch.socket, 'socket', return_value=sock):
            conn.connect()
            resolve.assert_called_once_with('jobs.example.org', 443, type=socket.SOCK_STREAM)
            sock.connect.assert_called_once_with(('8.8.8.8', 443))
            context.wrap_socket.assert_called_once_with(sock, server_hostname='jobs.example.org')
        self.assertIs(conn.sock, context.wrap_socket.return_value)

    def test_invalid_redirect_and_transport_failure(self):
        redirect = watch.Redirects('spigot', 17)
        for target in ('http://spigotmc.ru/threads/order.17/', 'https://127.0.0.1/threads/order.17/', 'https://spigotmc.ru/threads/order.18/'):
            with self.assertRaises(ValueError):
                redirect.redirect_request(watch.request.Request(URL), None, 302, 'Moved', {}, target)
        def broken(*args):
            raise watch.http.client.IncompleteRead(b'')
        self.assertEqual(watch.observe(dict(url=FEED, source='spigot', remote=0), broken)['status'], 'error')

    def test_transport_states(self):
        job=dict(url=FEED,source='spigot',remote=0,etag='"a"',modified='')
        def response(code):
            def call(*args):raise HTTPError(FEED,code,'',{'Retry-After':'1800'},None)
            return call
        self.assertEqual(watch.observe(job,response(304)),{'status':'same'})
        err=watch.observe(job,response(429))
        self.assertEqual((err['status'],err['retry'],err['site_pause']),('error',1800,True))
        self.assertEqual(watch.retry_seconds('1209600'),1209600)
        self.assertEqual(watch.retry_seconds('000000000000000001'),1)
        self.assertEqual(watch.observe(job,lambda *args:('<html>sign in</html>',{}))['status'],'error')
        for url in (URL.replace('spigotmc.ru','example.com'),URL.replace('17','18'),URL+'?redirect=1'):
            with self.assertRaises(ValueError):watch.checked_url(url,'spigot',17,True)


if __name__=='__main__':
    unittest.main()
