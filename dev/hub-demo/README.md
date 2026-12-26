# Log hub demo harness

Local-only test rig for the `prototype/log-hub` branch. Nothing here ships.

| File | What it does |
|---|---|
| `mock-server.js` | Port 9000: fake upstream API (`/ok`, `/rate` 429, `/500`, `/slow`, `/flags`, `/echo`). Port 9100: fake aggregator and webhook receiver; `GET /_received?path=/hooks` shows what arrived, any path containing `fail` answers 503. |
| `plugins/demo-crm-sync.php` | Makes nine requests on `/?demo_sync=1` (front) and one on `wp-admin/?demo_sync=1` (admin), so caller and context show up. |
| `plugins/demo-cache-shim.php` | Answers `cache.local.test` from `pre_http_request`, to show short-circuit logging. |
| `mu-plugins/lhr-demo-env.php` | Lets hub deliveries reach `localhost:9100` (wp_safe_remote_post blocks it otherwise) and adds a code-defined rule. |
| `rules.json`, `webhooks.json`, `forwarders.json` | The demo config. |
| `screenshots.mjs` | Headless Chromium screenshots of the admin tabs. |

## Run it (WordPress Studio CLI)

```sh
node dev/hub-demo/mock-server.js &
studio site create --path ~/sites/hub
ln -s "$PWD" ~/sites/hub/wp-content/plugins/log-http-requests
cp dev/hub-demo/plugins/* ~/sites/hub/wp-content/plugins/
mkdir -p ~/sites/hub/wp-content/mu-plugins && cp dev/hub-demo/mu-plugins/* ~/sites/hub/wp-content/mu-plugins/
cd ~/sites/hub
studio wp plugin activate log-http-requests demo-crm-sync demo-cache-shim
studio wp option update lhr_rules --format=json "$(cat <repo>/dev/hub-demo/rules.json)"
studio wp option update lhr_webhooks --format=json "$(cat <repo>/dev/hub-demo/webhooks.json)"
studio wp option update lhr_forwarders --format=json "$(cat <repo>/dev/hub-demo/forwarders.json)"
studio wp lhr hub run                      # sets forwarder cursors
curl -s "http://localhost:8890/?demo_sync=1" >/dev/null
studio wp lhr search "-action:hub"
studio wp lhr source create shop-worker   # prints an ingest token
curl -X POST http://localhost:8890/wp-json/lhr/v1/ingest -H "Authorization: Bearer <token>" \
  -d '{"message":"Order 1042 sync failed","level":"error"}'
studio wp lhr hub run                      # sends webhooks and forwarder batches
curl -s localhost:9100/_received | less
```

Read API and MCP need an application password:
`studio wp user application-password create admin demo --porcelain`, then
`curl -u admin:<password> "http://localhost:8890/wp-json/lhr/v1/logs?search=status:4"`.
