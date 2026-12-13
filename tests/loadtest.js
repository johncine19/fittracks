/**
 * FitTracks Staged Load Test (k6)
 * Sized safely for Render Free / Starter + TiDB Cloud Serverless.
 *
 * Usage (PowerShell):
 *   1. Install k6:  winget install k6 --source winget
 *   2. Public-only test:
 *      $env:BASE_URL="https://your-app.onrender.com"; k6 run tests/loadtest.js
 *   3. Authenticated member test (logs in ONCE in setup() to avoid login IP rate-limit):
 *      $env:BASE_URL="https://your-app.onrender.com"
 *      $env:TEST_EMAIL="member@example.com"
 *      $env:TEST_PASSWORD="your-password"
 *      k6 run tests/loadtest.js
 *
 * Outputs:
 *   - Terminal summary table (p50, p95, p99, RPS, error rate, max VUs)
 *   - tests/loadtest-report.html (shareable HTML report for documentation/slides)
 */

import http from 'k6/http';
import { check, sleep, group } from 'k6';
import { Rate, Trend } from 'k6/metrics';

const BASE_URL = (__ENV.BASE_URL || 'http://localhost/Fittracks_before_test').replace(/\/+$/, '');
const TEST_EMAIL = __ENV.TEST_EMAIL || '';
const TEST_PASSWORD = __ENV.TEST_PASSWORD || '';
const SESSION_COOKIE = __ENV.SESSION_COOKIE || ''; // Optional: PHPSESSID=... from browser DevTools

const errorRate = new Rate('fittracks_errors');
const pageDuration = new Trend('fittracks_page_ms', true);

// Gentle staged ramp tailored for Render Free (0.1 CPU / 512 MB RAM) + TiDB Serverless:
//   Stage 1: 10 VUs  (light load)
//   Stage 2: 25 VUs  (moderate load)
//   Stage 3: 50 VUs  (heavy load)
//   Stage 4: 75 VUs  (stress test — find saturation point)
//   Stage 5:  0 VUs  (cool down)
export const options = {
    stages: [
        { duration: '30s', target: 10 },
        { duration: '45s', target: 25 },
        { duration: '45s', target: 50 },
        { duration: '45s', target: 75 },
        { duration: '20s', target: 0 },
    ],
    thresholds: {
        http_req_failed: ['rate<0.05'],        // < 5% failed HTTP requests
        http_req_duration: ['p(95)<2500'],     // 95% of requests under 2.5s
        fittracks_errors: ['rate<0.05'],
    },
};

function extractCsrfToken(html) {
    const m = String(html || '').match(/name=["']csrf_token["'][^>]*value=["']([^"']+)["']/i)
        || String(html || '').match(/value=["']([^"']+)["'][^>]*name=["']csrf_token["']/i);
    return m ? m[1] : '';
}

function buildCookieHeader(jarOrCookies) {
    if (!jarOrCookies) return '';
    return Object.entries(jarOrCookies)
        .map(([name, vals]) => {
            const v = Array.isArray(vals) && vals.length > 0 ? vals[0].value : vals;
            return v ? `${name}=${v}` : '';
        })
        .filter(Boolean)
        .join('; ');
}

export function setup() {
    // Warm up Render Free instance (in case it spun down after inactivity)
    http.get(`${BASE_URL}/index.php`, { timeout: '60s' });

    if (SESSION_COOKIE) {
        return { cookieHeader: SESSION_COOKIE, authenticated: true };
    }

    if (!TEST_EMAIL || !TEST_PASSWORD) {
        console.log('[setup] No TEST_EMAIL/TEST_PASSWORD provided — running public pages load test.');
        return { cookieHeader: '', authenticated: false };
    }

    // 1. Fetch login page to get CSRF token + initial PHPSESSID
    const loginPageRes = http.get(`${BASE_URL}/index.php?page=login`, { timeout: '30s' });
    const csrfToken = extractCsrfToken(loginPageRes.body);
    const initCookie = buildCookieHeader(loginPageRes.cookies);

    if (!csrfToken) {
        console.warn('[setup] Could not extract csrf_token from login page — falling back to public mode.');
        return { cookieHeader: '', authenticated: false };
    }

    // 2. Log in ONCE (avoids tripping login_ip rate limiter)
    const loginRes = http.post(
        `${BASE_URL}/index.php?page=login`,
        {
            csrf_token: csrfToken,
            email: TEST_EMAIL,
            password: TEST_PASSWORD,
        },
        {
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded',
                ...(initCookie ? { Cookie: initCookie } : {}),
            },
            redirects: 0,
            timeout: '30s',
        }
    );

    const mergedCookies = Object.assign({}, loginPageRes.cookies || {}, loginRes.cookies || {});
    const authCookie = buildCookieHeader(mergedCookies);
    const loggedIn = loginRes.status === 302 && !!authCookie;

    if (loggedIn) {
        console.log('[setup] Authenticated test session established successfully.');
    } else {
        console.warn(`[setup] Login returned HTTP ${loginRes.status} — falling back to public mode.`);
    }

    return { cookieHeader: loggedIn ? authCookie : '', authenticated: loggedIn };
}

function hitPage(name, path, headers) {
    const res = http.get(`${BASE_URL}${path}`, {
        headers,
        tags: { page: name },
        timeout: '25s',
    });

    pageDuration.add(res.timings.duration, { page: name });

    const ok = check(res, {
        [`${name}: HTTP 200`]: (r) => r.status === 200,
        [`${name}: no PHP fatal error`]: (r) =>
            !String(r.body || '').includes('Fatal error') &&
            !String(r.body || '').includes('Uncaught PDOException'),
    });

    errorRate.add(!ok);
    return res;
}

export default function (data) {
    const headers = data && data.cookieHeader ? { Cookie: data.cookieHeader } : {};

    if (data && data.authenticated) {
        group('Authenticated Member Flow', () => {
            hitPage('dashboard', '/index.php?page=dashboard', headers);
            sleep(1.5 + Math.random() * 1.5);

            hitPage('progress', '/index.php?page=progress', headers);
            sleep(1.5 + Math.random() * 1.5);

            hitPage('my_workout', '/index.php?page=my_workout', headers);
            sleep(1.5 + Math.random() * 1.5);

            hitPage('memberships', '/index.php?page=memberships', headers);
            sleep(1.5 + Math.random() * 1.5);

            hitPage('gym_map', '/index.php?page=gym_map', headers);
            sleep(1.5 + Math.random() * 1.5);
        });
    } else {
        group('Public Visitor Flow', () => {
            hitPage('landing', '/index.php', headers);
            sleep(1.5 + Math.random() * 1.5);

            hitPage('login', '/index.php?page=login', headers);
            sleep(1.5 + Math.random() * 1.5);
        });
    }
}

export function handleSummary(data) {
    const m = data.metrics || {};
    const dur = (m.http_req_duration && m.http_req_duration.values) || {};
    const reqs = (m.http_reqs && m.http_reqs.values) || {};
    const failed = (m.http_req_failed && m.http_req_failed.values) || {};
    const vusMax = (m.vus_max && m.vus_max.values && m.vus_max.values.max) || 0;

    const totalReqs = Math.round(reqs.count || 0);
    const rps = (reqs.rate || 0).toFixed(2);
    const errPct = ((failed.rate || 0) * 100).toFixed(2);
    const p50 = (dur.med || 0).toFixed(0);
    const p95 = (dur['p(95)'] || 0).toFixed(0);
    const p99 = (dur['p(99)'] || 0).toFixed(0);
    const avg = (dur.avg || 0).toFixed(0);
    const timestamp = new Date().toISOString();

    const html = `<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>FitTracks Load Test Report</title>
<style>
  body { font-family: system-ui, -apple-system, sans-serif; background: #0b0f14; color: #f1f5f9; margin: 0; padding: 32px; }
  .wrap { max-width: 820px; margin: 0 auto; background: #111827; border: 1px solid #1f2937; border-radius: 16px; padding: 28px; }
  h1 { margin: 0 0 6px; font-size: 24px; }
  .sub { color: #94a3b8; font-size: 13px; margin: 0 0 24px; }
  .grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 14px; margin-bottom: 24px; }
  .card { background: #0f172a; border: 1px solid #1e293b; border-radius: 12px; padding: 16px; }
  .label { font-size: 11px; text-transform: uppercase; letter-spacing: 0.05em; color: #94a3b8; font-weight: 700; }
  .val { font-size: 26px; font-weight: 800; margin-top: 6px; color: #84cc16; }
  .val.warn { color: #f59e0b; }
  .val.bad { color: #ef4444; }
  table { width: 100%; border-collapse: collapse; font-size: 13.5px; }
  th, td { text-align: left; padding: 10px 12px; border-bottom: 1px solid #1e293b; }
  th { color: #94a3b8; font-weight: 600; }
</style>
</head>
<body>
  <div class="wrap">
    <h1>FitTracks Load Test Summary</h1>
    <p class="sub">Target: ${BASE_URL} &bull; Run at ${timestamp}</p>
    <div class="grid">
      <div class="card"><div class="label">Peak Concurrent Users</div><div class="val">${vusMax} VUs</div></div>
      <div class="card"><div class="label">Total Requests</div><div class="val">${totalReqs}</div></div>
      <div class="card"><div class="label">Throughput</div><div class="val">${rps} req/s</div></div>
      <div class="card"><div class="label">Error Rate</div><div class="val ${Number(errPct) > 1 ? 'bad' : ''}">${errPct}%</div></div>
    </div>
    <table>
      <thead><tr><th>Metric</th><th>Value</th></tr></thead>
      <tbody>
        <tr><td>Average Response Time</td><td>${avg} ms</td></tr>
        <tr><td>Median (p50) Response Time</td><td>${p50} ms</td></tr>
        <tr><td>95th Percentile (p95)</td><td>${p95} ms</td></tr>
        <tr><td>99th Percentile (p99)</td><td>${p99} ms</td></tr>
      </tbody>
    </table>
  </div>
</body>
</html>`;

    return {
        'tests/loadtest-report.html': html,
        stdout: `\n=== FitTracks k6 Load Test Summary ===\n` +
            `Target:        ${BASE_URL}\n` +
            `Peak VUs:      ${vusMax}\n` +
            `Total Reqs:    ${totalReqs} (${rps} req/s)\n` +
            `Error Rate:    ${errPct}%\n` +
            `Latency avg:   ${avg} ms | p50: ${p50} ms | p95: ${p95} ms | p99: ${p99} ms\n` +
            `HTML Report:   tests/loadtest-report.html\n\n`,
    };
}
