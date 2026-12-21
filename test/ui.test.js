'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('fs');
const path = require('path');

const pub = path.join(__dirname, '..', 'public');

test('13. index.html tem as metatags de app iOS e o manifest; manifest é standalone e se chama Win.Calend', () => {
  const html = fs.readFileSync(path.join(pub, 'index.html'), 'utf8');
  assert.match(html, /<meta name="viewport" content="[^"]*viewport-fit=cover/);
  assert.match(html, /<meta name="apple-mobile-web-app-capable" content="yes">/);
  assert.match(html, /<meta name="apple-mobile-web-app-title" content="Win.Calend">/);
  assert.match(html, /<meta name="apple-mobile-web-app-status-bar-style"/);
  assert.match(html, /<link rel="apple-touch-icon" href="\/icons\/apple-touch-icon.png">/);
  assert.match(html, /<link rel="manifest" href="\/manifest.webmanifest">/);
  assert.match(html, /<title>Win.Calend<\/title>/);

  const manifest = JSON.parse(fs.readFileSync(path.join(pub, 'manifest.webmanifest'), 'utf8'));
  assert.equal(manifest.name, 'Win.Calend');
  assert.equal(manifest.short_name, 'Win.Calend');
  assert.equal(manifest.display, 'standalone');
  for (const icon of manifest.icons) assert.ok(fs.existsSync(path.join(pub, icon.src)), icon.src);
  assert.ok(fs.existsSync(path.join(pub, 'icons', 'apple-touch-icon.png')));

  const css = fs.readFileSync(path.join(pub, 'style.css'), 'utf8');
  assert.match(css, /safe-area-inset-bottom/);
  assert.match(css, /prefers-color-scheme: dark/);
  assert.match(css, /-apple-system/);
});
