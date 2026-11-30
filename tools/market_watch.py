"""Poll configured public forum feeds and followed XenForo threads."""
import argparse
from datetime import datetime, timezone
from email.utils import parsedate_to_datetime
from hashlib import sha256
from html.parser import HTMLParser
import json
import http.client
import ipaddress
import socket
import ssl
import os
from pathlib import Path
import re
import subprocess
import sys
import time
from urllib import error, parse, request
from xml.etree import ElementTree

ROOT = Path(__file__).resolve().parents[1]
SITES = {
    'spigot': ('spigotmc.ru', '/forums/poisk-sotrudnikov-ili-frilanserov.108/index.rss'),
    'black': ('black-minecraft.com', '/forums/nabor-sotrudnikov.80/index.rss'),
}
THREAD = re.compile(r'/threads/(?:[a-zA-Z0-9_%.-]+\.)?([1-9][0-9]{0,14})/(?:page-([1-9][0-9]{0,6}))?')
VOID = set('area base br col embed hr img input link meta param source track wbr'.split())
LIMIT = 3 * 1024 * 1024


def register_site(job):
    """Accept the endpoint supplied by the local Workspace service for this section."""
    site = job['source']
    host, feed = job.get('host', ''), job.get('feed_path', '')
    if site in SITES:
        if (host, feed) != SITES[site]:
            raise ValueError('Адрес площадки изменился')
        return
    if not re.fullmatch(r'(?:[a-z0-9-]+\.)+[a-z]{2,63}', host):
        raise ValueError('Некорректный домен площадки')
    if not re.fullmatch(r'/forums/(?:[a-zA-Z0-9_%.-]+\.)?[1-9][0-9]*/index\.rss', feed):
        raise ValueError('Некорректный путь раздела')
    expected = 'xf_' + sha256((host + feed[:-len('index.rss')]).encode()).hexdigest()[:24]
    if site != expected:
        raise ValueError('Адрес не соответствует выбранной площадке')
    SITES[site] = (host, feed)


def checked_url(url, site, thread=0, pages=False):
    host, feed = SITES[site]
    u = parse.urlsplit(url)
    if u.scheme != 'https' or u.netloc != host or u.query or u.fragment:
        raise ValueError('Недопустимый адрес источника')
    if not thread:
        if u.path != feed:
            raise ValueError('Адрес RSS изменился')
    else:
        m = THREAD.fullmatch(u.path)
        if not m or int(m[1]) != thread or (m[2] and not pages):
            raise ValueError('Адрес темы изменился')
    return url


def public_addresses(host, port):
    """Resolve once, reject non-public answers, and connect only to those addresses."""
    addresses = []
    for family, _, _, _, sockaddr in socket.getaddrinfo(host, port, type=socket.SOCK_STREAM):
        ip = ipaddress.ip_address(sockaddr[0])
        effective = getattr(ip, 'ipv4_mapped', None) or ip
        if (not effective.is_global or effective.is_multicast or effective.is_reserved
                or effective.is_unspecified or effective.is_loopback or effective.is_link_local):
            raise ValueError('DNS площадки содержит непубличный адрес')
        if family not in (socket.AF_INET, socket.AF_INET6):
            raise ValueError('Неподдерживаемый тип адреса площадки')
        if (family, sockaddr) not in addresses:
            addresses.append((family, sockaddr))
    if not addresses:
        raise ValueError('DNS площадки не содержит адресов')
    return addresses


class PublicHTTPSConnection(http.client.HTTPSConnection):
    def connect(self):
        if self._tunnel_host:
            raise ValueError('Прокси для мониторинга запрещён')
        addresses = public_addresses(self.host, self.port)
        deadline = time.monotonic() + self.timeout
        last_error = None
        for family, address in addresses:
            remaining = deadline - time.monotonic()
            if remaining <= 0:
                break
            sock = socket.socket(family, socket.SOCK_STREAM)
            try:
                sock.settimeout(remaining)
                sock.connect(address)
                # Preserve hostname verification and SNI, without a second DNS lookup.
                self.sock = self._context.wrap_socket(sock, server_hostname=self.host)
                self.sock.settimeout(self.timeout)
                return
            except OSError as exc:
                last_error = exc
                sock.close()
        raise last_error or TimeoutError('Истекло время соединения с площадкой')


class PublicHTTPSHandler(request.HTTPSHandler):
    def https_open(self, req):
        return self.do_open(PublicHTTPSConnection, req, context=ssl.create_default_context())


class Redirects(request.HTTPRedirectHandler):
    max_redirections = 3

    def __init__(self, site, thread):
        self.site, self.thread = site, thread

    def redirect_request(self, req, fp, code, msg, headers, newurl):
        checked_url(newurl, self.site, self.thread, True)
        return super().redirect_request(req, fp, code, msg, headers, newurl)


def fetch(job, url, conditional=False):
    checked_url(url, job['source'], job['remote'], True)
    headers = {'User-Agent': 'CajeerWorkspace/2.2.2 public order monitor', 'Accept': 'application/rss+xml, application/xml, text/html;q=0.8', 'Accept-Encoding': 'identity'}
    if conditional:
        for key, header in [('etag', 'If-None-Match'), ('modified', 'If-Modified-Since')]:
            if job.get(key):
                headers[header] = job[key]
    opener = request.build_opener(request.ProxyHandler({}), PublicHTTPSHandler(), Redirects(job['source'], job['remote']))
    with opener.open(request.Request(url, headers=headers), timeout=15) as response:
        if response.status != 200:
            raise ValueError('Неожиданный статус источника')
        data = response.read(LIMIT + 1)
        if len(data) > LIMIT:
            raise ValueError('Страница превысила лимит размера')
        return data.decode('utf-8-sig'), response.headers


def clean(text):
    return ' '.join(text.split())


def search_text(parts):
    return clean(''.join(c if c.isprintable() else ' ' for c in ''.join(parts)))[:500]


def fingerprint(parts):
    return sha256(clean(''.join(parts)).encode()).hexdigest()


class FeedBody(HTMLParser):
    def __init__(self):
        super().__init__(convert_charrefs=True)
        self.parts = []

    def handle_data(self, text):
        self.parts.append(text)

    def handle_starttag(self, tag, attrs):
        a = dict(attrs)
        if tag in ('a', 'img'):
            self.parts.append(' ' + (a.get('href') or a.get('data-src') or a.get('src') or '') + ' ')
        if tag in ('p', 'div', 'li', 'br'):
            self.parts.append(' ')


def feed_items(xml, site):
    if re.search(r'<!\s*(?:DOCTYPE|ENTITY)\b', xml, re.I):
        raise ValueError('Неподдерживаемая декларация XML')
    root = ElementTree.fromstring(xml)
    channel = root.find('channel')
    if root.tag != 'rss' or channel is None or not channel.findtext('title'):
        raise ValueError('Ожидалась публичная RSS-лента форума')
    rows = {}
    for item in channel.findall('item'):
        url = (item.findtext('link') or '').strip()
        m = THREAD.fullmatch(parse.urlsplit(url).path)
        if not m:
            raise ValueError('Не распознан идентификатор темы RSS')
        remote = int(m[1])
        checked_url(url, site, remote)
        title = clean(item.findtext('title') or '')
        if not title:
            raise ValueError('Пустой заголовок RSS')
        parser = FeedBody()
        parser.feed(item.findtext('{http://purl.org/rss/1.0/modules/content/}encoded') or item.findtext('description') or '')
        parser.close()
        when = parsedate_to_datetime(item.findtext('pubDate') or '')
        count = int(item.findtext('{http://purl.org/rss/1.0/modules/slash/}comments', '0'))
        if count < 0 or when.tzinfo is None:
            raise ValueError('Некорректные метаданные RSS')
        rows[remote] = dict(id=remote, title=title[:400], url=url, published=int(when.timestamp()), replies=count, hash=fingerprint(parser.parts), text=search_text(parser.parts))
    if len(rows) > 100:
        raise ValueError('Слишком много записей RSS')
    return sorted(rows.values(), key=lambda r: (r['published'], r['id']))


class ThreadPage(HTMLParser):
    """Only hash the rendered message bodies. Ignore user cards, signatures and changing view counters."""
    def __init__(self, url, remote):
        super().__init__(convert_charrefs=True)
        self.url, self.remote = url, remote
        self.stack, self.title, self.posts, self.pages = [], [], {}, {1: url}
        self.post, self.body, self.heading, self.nav, self.message = None, 0, 0, 0, 0
        self.parts = []
        self.texts = {}

    def handle_starttag(self, tag, attrs):
        a = dict(attrs)
        classes = (a.get('class') or '').split()
        marker = None
        post = re.fullmatch(r'post-([1-9]\d*)', a.get('data-content') or '')
        if tag == 'article' and post and 'message--post' in classes:
            self.post, marker = post[1], 'post'
        elif tag == 'h1' and 'p-title-value' in classes:
            self.heading, marker = 1, 'heading'
        elif self.post and 'message-body' in classes:
            self.message, marker = 1, 'message'
        elif self.message and not self.body and 'bbWrapper' in classes:
            self.body, self.parts, marker = 1, [], 'body'
        elif not self.nav and any(c.startswith('pageNav') for c in classes):
            self.nav, marker = 1, 'nav'
        if self.nav and tag == 'a' and a.get('href'):
            url = parse.urljoin(self.url, a['href'])
            parts = parse.urlsplit(url)
            m = THREAD.fullmatch(parts.path)
            if m and m[2] and int(m[1]) == self.remote and parts.netloc == parse.urlsplit(self.url).netloc and not (parts.query or parts.fragment):
                self.pages[int(m[2])] = url
        if self.body:
            if tag in ('br', 'div', 'p', 'li'):
                self.parts.append(' ')
            if tag in ('a', 'img'):
                self.parts.append(' ' + (a.get('href') or a.get('data-src') or a.get('src') or '') + ' ')
        if tag not in VOID:
            self.stack.append((tag, marker))

    def handle_startendtag(self, tag, attrs):
        self.handle_starttag(tag, attrs)
        if tag not in VOID:
            self.handle_endtag(tag)

    def handle_data(self, text):
        if self.heading:
            self.title.append(text)
        if self.body:
            self.parts.append(text)

    def handle_endtag(self, tag):
        if tag in VOID:
            return
        index = next((i for i in range(len(self.stack)-1, -1, -1) if self.stack[i][0] == tag), None)
        if index is None:
            return
        while len(self.stack) > index:
            _, marker = self.stack.pop()
            if marker == 'body':
                self.posts[self.post] = fingerprint(self.parts)
                self.texts[self.post] = search_text(self.parts)
                self.body = 0
            elif marker == 'post':
                self.post = None
            elif marker in ('heading', 'nav', 'message'):
                setattr(self, marker, 0)

    def result(self):
        title = clean(''.join(self.title))
        if not title or not self.posts:
            raise ValueError('Разметка темы недоступна или изменилась')
        return title[:400], self.posts


def retry_seconds(value):
    if not value:
        return 0
    if value.isascii() and value.isdigit():
        digits = value.lstrip('0') or '0'
        return min(253402300799, int(digits)) if len(digits)<=12 else 253402300799
    try:
        return max(0, int((parsedate_to_datetime(value) - datetime.now(timezone.utc)).total_seconds()))
    except (ValueError, TypeError, OverflowError):
        return 0


def observe(job, read=fetch):
    try:
        text, headers = read(job, job['url'], not job['remote'])
        if not job['remote']:
            return dict(status='ok', items=feed_items(text, job['source']), etag=headers.get('ETag', '')[:220], modified=headers.get('Last-Modified', '')[:120])
        page = ThreadPage(job['url'], job['remote'])
        page.feed(text)
        page.close()
        title, posts = page.result()
        texts = page.texts.copy()
        last = max(page.pages)
        if last > 1:
            last_url = checked_url(page.pages[last], job['source'], job['remote'], True)
            text, _ = read(job, last_url, False)
            tail = ThreadPage(last_url, job['remote'])
            tail.feed(text)
            tail.close()
            _, more = tail.result()
            posts.update(more)
            texts.update(tail.texts)
        sample = 0
        if last > 2:
            sample = min(max(int(job.get('middle', 2)), 2), last-1)
            path = parse.urlsplit(job['url']).path.rstrip('/')+'/page-'+str(sample)
            middle_url = checked_url(parse.urljoin(job['url'], path), job['source'], job['remote'], True)
            text, _ = read(job, middle_url, False)
            middle = ThreadPage(middle_url, job['remote'])
            middle.feed(text)
            middle.close()
            _, chunk = middle.result()
            posts.update(chunk)
            texts.update(middle.texts)
        return dict(status='ok', title=title, posts=posts, texts=texts, last=last, sample=sample)
    except error.HTTPError as e:
        if e.code == 304 and not job['remote'] and (job.get('etag') or job.get('modified')):
            return {'status': 'same'}
        return dict(status='error', error='HTTP '+str(e.code), retry=retry_seconds(e.headers.get('Retry-After')), site_pause=e.code in (403, 429, 503))
    except (ValueError, TypeError, OverflowError, OSError, http.client.HTTPException, ElementTree.ParseError) as e:
        return dict(status='error', error='Источник недоступен или формат изменился ('+type(e).__name__+')')


def cli(action, payload=None):
    proc = subprocess.run([os.environ.get('PHP_BIN', 'php'), str(ROOT/'bin/workspace'), 'market:'+action],
                          input=json.dumps(payload, ensure_ascii=False) if payload is not None else '', text=True, capture_output=True, timeout=60)
    if proc.returncode:
        raise RuntimeError('Workspace отказал в операции '+action)
    return json.loads(proc.stdout)


def main():
    p = argparse.ArgumentParser(description=__doc__)
    p.add_argument('--limit', default=6, type=int, choices=range(1, 31), metavar='1..30')
    args = p.parse_args()
    failures = 0
    for n in range(args.limit):
        job = cli('claim')
        if job is None:
            break
        if n:
            time.sleep(1)
        identity = {k: job[k] for k in ('source', 'remote', 'lease')}
        try:
            register_site(job)
            result = observe(job)
        except (ValueError, KeyError) as exc:
            result = dict(status='error', error='Некорректная конфигурация площадки ('+type(exc).__name__+')')
        try:
            status = cli('finish', {**identity, **result})
        except RuntimeError:
            # Invalid observations must not repeatedly occupy a lease without backoff.
            # A committed result is fenced by its token and returns superseded on replay.
            if result['status'] == 'error':
                raise
            status = cli('finish', {**identity, 'status': 'error', 'error': 'Workspace отклонил наблюдение'})
        print(job['source'], job['remote'] or 'rss', status, flush=True)
        failures += int(status == 'error')
    print("digests", cli("digest"), flush=True)
    return int(failures != 0)


if __name__ == '__main__':
    sys.exit(main())
