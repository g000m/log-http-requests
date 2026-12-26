// Mock upstream API (port 9000) and mock aggregator/webhook receiver (port 9100).
const http = require('http');
const received = [];
function body(req) { return new Promise(r => { let b = ''; req.on('data', c => b += c); req.on('end', () => r(b)); }); }
http.createServer(async (req, res) => {
  const b = await body(req);
  const url = new URL(req.url, 'http://x');
  const send = (code, obj, headers = {}) => { res.writeHead(code, Object.assign({ 'content-type': 'application/json' }, headers)); res.end(JSON.stringify(obj)); };
  switch (url.pathname) {
    case '/ok': return send(200, { ok: true }, { 'x-ratelimit-remaining': '41' });
    case '/rate': return send(429, { error: 'Too many requests' }, { 'retry-after': '30', 'x-ratelimit-remaining': '0' });
    case '/500': return send(500, { error: 'upstream exploded' });
    case '/slow': return setTimeout(() => send(200, { slow: true }), 1200);
    case '/flags': return send(200, { flags: { beta: false, newCheckout: false } });
    case '/echo': return send(200, { method: req.method, headers: req.headers, body: b });
    default: return send(200, { path: url.pathname, method: req.method, note: 'mock upstream', headers: req.headers });
  }
}).listen(9000);
http.createServer(async (req, res) => {
  const b = await body(req);
  const url = new URL(req.url, 'http://x');
  if (req.method === 'GET' && url.pathname === '/_received') {
    res.writeHead(200, { 'content-type': 'application/json' });
    const p = url.searchParams.get('path');
    return res.end(JSON.stringify(received.filter(r => !p || r.path.startsWith(p)), null, 2));
  }
  if (req.method === 'DELETE' && url.pathname === '/_received') { received.length = 0; res.writeHead(204); return res.end(); }
  let parsed = b; try { parsed = JSON.parse(b); } catch (e) {}
  received.push({ at: new Date().toISOString(), path: url.pathname, headers: req.headers, body: parsed });
  res.writeHead(url.pathname.includes('fail') ? 503 : 202, { 'content-type': 'application/json' });
  res.end('{"ok":true}');
}).listen(9100);
console.log('mock up');
