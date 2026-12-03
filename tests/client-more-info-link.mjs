/**
 * Banner link spec. Fails while BCEmergencyAlert assigns messageInfoURL
 * straight to an anchor href. Passes once the link is set only for an
 * http(s) URL whose host is the page host.
 *
 * Run: node tests/client-more-info-link.mjs
 */

import { createServer } from 'node:http';
import { readFile } from 'node:fs/promises';
import { spawn } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import path from 'node:path';

const repoRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const template = `
<template id="bc-alert-template">
  <div id="ravealertheader">
    <div class="container py-3">
      <div class="row" id="ravealertemergencyrow" hidden>
        <div id="ravealerticon" class="col-sm-2"></div>
        <div class="col-sm-10">
          <div id="ravealertmessage" class="bc-rave-alert-message">
            <h2 id="ravealertevent" class="bc-rave-alert-heading"></h2>
            <p id="ravealertcontent" class="bc-rave-alert-content"></p>
          </div>
        </div>
      </div>
      <div class="row" id="ravealertmanualrow" hidden></div>
    </div>
  </div>
</template>`;

/**
 * @param {string} body
 * @param {number} port
 */
function pageHtml(body, port) {
  return `<!DOCTYPE html>
<html><head><title>alert link test</title></head>
<body>
${template}
<bc-emergency-alert id="bc-emergency-alert" hidden></bc-emergency-alert>
<script>window.rave_alert_settings = ${JSON.stringify({
    rest_url: `http://college.test:${port}/wp-json/rave/v2/`,
    more_info_url: '',
    open_message_desc: '',
    open_message_class: '',
    is_homepage: '1',
  })};</script>
${body}
</body></html>`;
}

/**
 * @param {import('node:http').Server} server
 * @param {(req: import('node:http').IncomingMessage, res: import('node:http').ServerResponse) => Promise<void>} handler
 */
async function listen(handler) {
  const server = createServer((req, res) => {
    handler(req, res).catch((error) => {
      res.writeHead(500);
      res.end(String(error));
    });
  });
  await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
  const address = server.address();
  const port = typeof address === 'object' && address ? address.port : 0;
  return { server, port };
}

/**
 * @param {string} url
 * @returns {Promise<{heading: string, links: {text: string, href: string, host: string, protocol: string}[]}>}
 */
function openInChrome(url) {
  return new Promise((resolve, reject) => {
    const chrome = spawn('/opt/google/chrome/chrome', [
      '--headless=new',
      '--disable-gpu',
      '--no-sandbox',
      '--disable-dev-shm-usage',
      '--user-data-dir=/tmp/rave-alert-link-test-chrome',
      '--host-resolver-rules=MAP college.test 127.0.0.1',
      '--virtual-time-budget=4000',
      '--dump-dom',
      url,
    ]);
    let stdout = '';
    let stderr = '';
    chrome.stdout.on('data', (chunk) => {
      stdout += chunk;
    });
    chrome.stderr.on('data', (chunk) => {
      stderr += chunk;
    });
    const timer = setTimeout(() => {
      chrome.kill('SIGKILL');
    }, 15000);
    chrome.on('close', () => {
      clearTimeout(timer);
      const withoutTemplate = stdout.replace(/<template[\s\S]*?<\/template>/, '');
      const headingMatch = withoutTemplate.match(/id="ravealertevent"[^>]*>([^<]*)</);
      const links = [];
      const anchorPattern = /<a\b([^>]*)>([^<]*)<\/a>/g;
      let match = anchorPattern.exec(stdout);
      while (match) {
        const attrs = match[1];
        const hrefMatch = attrs.match(/\shref="([^"]*)"/);
        links.push({
          text: match[2],
          href: hrefMatch ? hrefMatch[1] : '',
          host: '',
          protocol: '',
        });
        match = anchorPattern.exec(stdout);
      }
      if (!stdout.includes('ravealertevent') && !stdout.includes('<html')) {
        reject(new Error(`Chrome produced no document\n${stderr.slice(0, 500)}`));
        return;
      }
      resolve({
        heading: headingMatch ? headingMatch[1] : '',
        links,
        html: stdout,
      });
    });
  });
}

/**
 * Fill host and protocol from the absolute href Chrome wrote into the DOM.
 *
 * @param {{href: string, host: string, protocol: string}} link
 */
function describeResolvedLink(link, port) {
  try {
    const url = new URL(link.href, `http://college.test:${port}/`);
    link.host = url.host;
    link.protocol = url.protocol;
    link.resolved = url.href;
  } catch {
    link.host = '';
    link.protocol = '';
    link.resolved = link.href;
  }
  return link;
}

const failures = [];

/**
 * @param {boolean} condition
 * @param {string} message
 */
function expect(condition, message) {
  if (!condition) {
    failures.push(message);
  }
}

const directCases = [
  { name: 'protocol-relative attacker host', messageInfoURL: '//evil.example', offsite: true },
  { name: 'backslash attacker host', messageInfoURL: '/\\evil.example', offsite: true },
  { name: 'absolute attacker url', messageInfoURL: 'https://evil.example/phish', offsite: true },
  { name: 'suffix host', messageInfoURL: 'https://college.test.evil.example/phish', offsite: true },
  { name: 'userinfo host', messageInfoURL: 'https://college.test@evil.example/', offsite: true },
  { name: 'javascript url', messageInfoURL: 'javascript:alert(1)', offsite: true },
  { name: 'decimal ipv4 host', messageInfoURL: '//134744072', offsite: true },
];

const { server, port } = await listen(async (req, res) => {
  const requestUrl = new URL(req.url || '/', `http://127.0.0.1:${port}`);
  if (requestUrl.pathname === '/src/classes/BCEmergencyAlertWC.js') {
    const source = await readFile(path.join(repoRoot, 'src/classes/BCEmergencyAlertWC.js'));
    res.writeHead(200, { 'content-type': 'text/javascript' });
    res.end(source);
    return;
  }
  if (requestUrl.pathname === '/src/index.js') {
    const source = await readFile(path.join(repoRoot, 'src/index.js'));
    res.writeHead(200, { 'content-type': 'text/javascript' });
    res.end(source);
    return;
  }
  if (requestUrl.pathname.startsWith('/wp-json/rave/v2/alerts/')) {
    res.writeHead(200, { 'content-type': 'application/json' });
    res.end(JSON.stringify({
      identifier: '/evil.example',
      severity: 'Extreme',
      message: {
        event: 'Emergency',
        headline: 'Headline from feed',
        description: 'Description',
        class: 'text-white bg-danger',
        more_info: '//evil.example',
      },
    }));
    return;
  }
  if (requestUrl.pathname.startsWith('/case/')) {
    const encoded = requestUrl.pathname.slice('/case/'.length);
    const messageInfoURL = decodeURIComponent(encoded);
    const html = pageHtml(`
      <script type="module">
        import BCEmergencyAlert from '/src/classes/BCEmergencyAlertWC.js';
        customElements.define('bc-emergency-alert', BCEmergencyAlert);
        const alertElement = document.getElementById('bc-emergency-alert');
        alertElement.show({
          alertId: 'case',
          alertClass: 'text-white bg-danger',
          messageHeading: 'Emergency',
          messageText: 'Headline',
          messageInfoURL: ${JSON.stringify(messageInfoURL)}
        });
      </script>`, port);
    res.writeHead(200, { 'content-type': 'text/html' });
    res.end(html);
    return;
  }
  if (requestUrl.pathname === '/fetch-case') {
    const html = pageHtml(`<script type="module" src="/src/index.js"></script>`, port);
    res.writeHead(200, { 'content-type': 'text/html' });
    res.end(html);
    return;
  }
  if (requestUrl.pathname === '/safe-case') {
    const html = pageHtml(`
      <script type="module">
        import BCEmergencyAlert from '/src/classes/BCEmergencyAlertWC.js';
        customElements.define('bc-emergency-alert', BCEmergencyAlert);
        document.getElementById('bc-emergency-alert').show({
          alertId: '42',
          alertClass: 'text-white bg-danger',
          messageHeading: 'Emergency',
          messageText: 'Headline',
          messageInfoURL: ${JSON.stringify(`http://college.test:${port}/blog/bc-alert/42`)}
        });
      </script>`, port);
    res.writeHead(200, { 'content-type': 'text/html' });
    res.end(html);
    return;
  }
  res.writeHead(404);
  res.end('not found');
});

try {
  for (const testCase of directCases) {
    const target = `http://college.test:${port}/case/${encodeURIComponent(testCase.messageInfoURL)}`;
    const page = await openInChrome(target);
    expect(page.heading === 'Emergency', `${testCase.name}: alert heading was not shown (${page.heading})`);
    const links = page.links.map((link) => describeResolvedLink(link, port));
    const offsite = links.filter((link) => link.host !== `college.test:${port}` || (link.protocol !== 'http:' && link.protocol !== 'https:'));
    expect(
      offsite.length === 0,
      `${testCase.name}: More Information resolved off the college site: ${JSON.stringify(links)}`
    );
  }

  const safePage = await openInChrome(`http://college.test:${port}/safe-case`);
  const safeLinks = safePage.links.map((link) => describeResolvedLink(link, port));
  expect(
    safeLinks.some((link) => link.text === 'More Information' && link.host === `college.test:${port}` && link.protocol === 'http:'),
    `numeric same-host link was not rendered: ${JSON.stringify(safeLinks)} heading=${safePage.heading}`
  );

  const fetchPage = await openInChrome(`http://college.test:${port}/fetch-case`);
  expect(fetchPage.heading === 'Emergency', `index.js did not render the feed alert (${fetchPage.heading}) html=${fetchPage.html.slice(0, 400)}`);
  const fetchLinks = fetchPage.links.map((link) => describeResolvedLink(link, port));
  const fetchOffsite = fetchLinks.filter((link) => link.host !== `college.test:${port}`);
  expect(
    fetchOffsite.length === 0,
    `index.js assigned the feed more_info to an off-site link: ${JSON.stringify(fetchLinks)}`
  );
} finally {
  server.close();
}

if (failures.length) {
  console.error('FAIL client more info link');
  for (const failure of failures) {
    console.error(` - ${failure}`);
  }
  process.exit(1);
}

console.log('PASS client more info link');
