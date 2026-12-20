"""Opt-in native smoke: python3 fixtures/smoke.py frankenphp|roadrunner /path/to/binary."""

import concurrent.futures
import http.client
import json
import os
from pathlib import Path
import signal
import socket
import subprocess
import sys
import tempfile
import time

ROOT = Path(__file__).resolve().parents[1]


def check(runtime, binary):
    with socket.socket() as listener:
        listener.bind(('127.0.0.1', 0))
        address, port = listener.getsockname()
    with tempfile.TemporaryDirectory() as temp:
        path = Path(temp)
        if runtime == 'frankenphp':
            command = [binary, 'php-server', '--listen', f'{address}:{port}',
                       '--root', 'fixtures/frankenphp', '--worker', 'fixtures/frankenphp/index.php,1']
        else:
            config = path / 'rr.yaml'
            config.write_text((ROOT / 'fixtures/rr.yaml').read_text().replace('8081', str(port)))
            command = [binary, 'serve', '-w', str(ROOT), '-c', str(config)]
        log = path / 'server.log'
        with log.open('wb') as output:
            server = subprocess.Popen(command, cwd=ROOT, stdout=output, stderr=output,
                                      env={**os.environ, 'XDEBUG_MODE': 'off'}, start_new_session=True)
        try:
            def request(method, uri, identity=''):
                conn = http.client.HTTPConnection(address, port, timeout=8)
                try:
                    headers = {'X-Identity': identity, 'Content-Type': 'text/plain'}
                    if identity == 'alice':
                        headers['Cookie'] = 'probe=alice-cookie'
                    conn.request(method, uri, identity if method == 'POST' else None, headers)
                    response = conn.getresponse()
                    return response.status, response.headers, response.read()
                finally:
                    conn.close()

            deadline = time.monotonic() + 15
            while True:
                try:
                    first = request('POST', '/', 'alice')
                    break
                except ConnectionRefusedError:
                    if server.poll() is not None or time.monotonic() > deadline:
                        raise
                    time.sleep(0.05)
            second = request('POST', '/', 'bob')
            third = request('POST', '/', 'carol')

            def probe(result, identity, count, cookie=None):
                status, headers, body = result
                assert status == 201, result
                assert headers.get_all('Set-Cookie') == ['one=1', 'two=2'], result
                data = json.loads(body)
                assert (data['identity'], data['cookie'], data['body'], data['count']) == (
                    identity, cookie, identity, count), data
                return data['boot']

            boot = probe(first, 'alice', 1, 'alice-cookie')
            assert probe(second, 'bob', 2) == boot
            assert probe(third, 'carol', 1) != boot
            status, _, body = request('HEAD', '/')
            assert (status, body) == (201, b''), (status, body)
            status, _, body = request('GET', '/fail')
            assert (status, body) == (500, b''), (status, body)

            with concurrent.futures.ThreadPoolExecutor() as executor:
                slow = executor.submit(request, 'POST', '/slow', 'dave')
                deadline = time.monotonic() + 8
                while 'fixture-slow-started' not in log.read_text():
                    if slow.done():
                        raise AssertionError(f'Slow response finished before shutdown: {slow.result()}')
                    if time.monotonic() > deadline:
                        raise TimeoutError('Worker did not start slow request')
                    time.sleep(0.02)
                server.send_signal(signal.SIGTERM)
                probe(slow.result(), 'dave', 1)
            assert server.wait(timeout=10) == 0
            print(f'{runtime}: sequential PSR requests, recycling, failure and in-flight SIGTERM smoke passed')
        except Exception:
            print(log.read_text(), file=sys.stderr)
            raise
        finally:
            if server.poll() is None:
                os.killpg(server.pid, signal.SIGKILL)
                server.wait(timeout=5)


if __name__ == '__main__':
    if len(sys.argv) != 3 or sys.argv[1] not in ('frankenphp', 'roadrunner'):
        sys.exit(__doc__)
    check(sys.argv[1], str(Path(sys.argv[2]).resolve()))
