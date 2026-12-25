// Run generated production JavaScript with deterministic browser APIs/timers.
'use strict';
const fs = require('node:fs');
const vm = require('node:vm');
const assert = require('node:assert/strict');
const html = fs.readFileSync(process.argv[2], 'utf8');
const scripts = input => Array.from(input.matchAll(/<script nonce="[^"]+">([\s\S]*?)<\/script>/g), m => new vm.Script(m[1]));
const target = 'https://target.example/?token=TARGET_SECRET';
const [fallback, main] = scripts(html);
assert.match(html, /<a href="https:\/\/target.example\/\?token=TARGET_SECRET" id="continue" rel="noreferrer">Continue to target.example<\/a>/);
assert.equal(new Set([...html.matchAll(/<script nonce="([^"]+)"/g)].map(m=>m[1])).size, 1);
assert.match(html, /<meta name="referrer" content="no-referrer">/);
for (const path of ['/other\\..\\loop','/other/%2e%2e/loop','/%6Coop']) {
  assert.equal(decodeURIComponent(new URL('https://links.example.com' + path).pathname), '/loop');
}
assert.equal(new URL('https://[2001:0db8::1]/loop').hostname, '[2001:db8::1]');
function browser(stall, touch) {
  const timers = [], posts = [], redirects = [];
  const link = {};
  const ctx = {fillRect(){}, fillText(){}, measureText(){return {width: 12}}};
  const gl = {getExtension(){return null}, getParameter(){return 'test GPU'}};
  class Audio {
    createOscillator(){return {frequency:{}, connect(){}, start(){}}}
    createDynamicsCompressor(){return {connect(){}}}
    startRendering(){return stall === 'audio' ? new Promise(()=>{}) : Promise.resolve({getChannelData(){return new Float32Array(5000)}})}
  }
  const sandbox = {
    screen:{width:1920,height:1080,availWidth:1900,availHeight:1000,colorDepth:24},
    navigator:{languages:['en'],language:'en',hardwareConcurrency:8,platform:'test',userAgent:'Chrome/123',plugins:[{}]},
    document:{getElementById(){return link},createElement(){return {getContext(type){return type === '2d' ? ctx : gl},toDataURL(){return 'canvas'}}}},
    TextEncoder, Uint8Array, Float32Array,
    crypto:{subtle:{digest(){return stall === 'hash' ? new Promise(()=>{}) : Promise.resolve(new Uint8Array(32).buffer)}}},
    setTimeout(fn, ms){timers.push({fn,ms})},
    location:{replace(url){redirects.push(url)}},
    fetch(url, options){posts.push(JSON.parse(options.body));return Promise.resolve({ok:true})},
    OfflineAudioContext:Audio, chrome:{}
  };
  if (touch !== undefined) {
    sandbox.navigator.maxTouchPoints = touch;
    sandbox.devicePixelRatio = 0;
  }
  sandbox.window = sandbox;
  const ctxVM = vm.createContext(sandbox);
  const run = script => script.runInContext(ctxVM, {timeout:1000});
  return {timers, posts, redirects, run, link, sandbox};
}
const drain = async () => {for(let i=0;i<40;i++) await Promise.resolve()};
async function scenario(stall, touch) {
  const {timers, posts, redirects, run} = browser(stall, touch);
  run(fallback);
  run(main);
  await drain();
  if (stall) {
    assert.equal(posts.length, 0);
    timers.find(t=>t.ms===(stall === 'audio' ? 200 : 1000)).fn();
    await drain();
  }
  assert.equal(posts.length, 1);
  const fp = posts[0].fp;
  assert.equal(fp.scr[0], 1920);
  assert.equal(fp.cores, 8);
  assert.equal(fp.touch, touch ?? null);
  assert.equal(fp.dpr, touch === undefined ? null : 0);
  assert.ok(fp.tz);
  assert.equal(fp.to, stall === 'hash' ? 1 : undefined);
  assert.equal(fp.audioTo, stall === 'audio' ? 1 : undefined);
  if(stall !== 'hash') {
    assert.ok(fp.canvas);
    assert.ok(fp.gpu);
    assert.equal(fp.hl, 0);
    assert.ok(Array.isArray(fp.fonts));
  }
  assert.equal(redirects.length, 1);
  assert.equal(redirects[0], target);
  timers.find(t=>t.ms===1500).fn();
  assert.equal(redirects.length, 1);
}
(async()=>{
  for (const stall of [null,'audio','hash']) await scenario(stall);
  await scenario(null, 0);
  for (const ua of ['Android; wv) Chrome/123 Mobile','Android Chrome/123','Tablet Chrome/123','SamsungBrowser Chrome/123']) {
    const b = browser();
    Object.assign(b.sandbox.navigator, {userAgent:ua, plugins:[]});
    delete b.sandbox.chrome;
    b.run(fallback);
    b.run(main);
    await drain();
    assert.equal(b.posts[0].fp.hl, 0);
  }
  const broken = browser();
  delete broken.sandbox.screen;
  broken.run(fallback);
  broken.run(main);
  await drain();
  assert.match(broken.posts[0].fp.err, /screen/);
  assert.equal(broken.posts[0].fp.to, undefined);
  assert.deepEqual(broken.redirects, [target]);

  for (const support of ['keepalive','beacon','refused']) {
    const b = browser();
    let beacon;
    b.sandbox.Blob = Blob;
    if (support === 'keepalive') b.sandbox.Request = class {get keepalive(){return true}};
    b.sandbox.navigator.sendBeacon = (url, body) => {
      beacon = {url, body};
      return support !== 'refused';
    };
    b.run(fallback);
    b.run(main);
    await drain();
    assert.equal(!!beacon, support !== 'keepalive');
    if (beacon) {
      assert.equal(beacon.url, '/fp.php');
      assert.equal(beacon.body.type, 'application/json');
      assert.equal(JSON.parse(await beacon.body.text()).v, 7);
    }
    assert.equal(b.posts.length, support === 'beacon' ? 0 : 1);
    assert.deepEqual(b.redirects, [target]);
    assert.equal(b.link.onclick({preventDefault(){assert.fail('retry must stay clickable')}}), true);
  }
  const manual = browser();
  manual.run(fallback);
  let prevented = false;
  manual.link.onclick({preventDefault(){prevented=true}});
  manual.timers[0].fn();
  assert.equal(prevented, true);
  assert.deepEqual(manual.redirects, [target]);
  const disabled = browser();
  disabled.run(fallback); // The main block does not parse in an older browser.
  disabled.timers[0].fn();
  assert.deepEqual(disabled.redirects, [target]);
  assert.equal(disabled.posts.length, 0);

  const timerFirst = browser('hash');
  timerFirst.run(fallback);
  timerFirst.run(main);
  timerFirst.timers.find(t=>t.ms===1500).fn();
  timerFirst.timers.find(t=>t.ms===1000).fn();
  await drain();
  assert.deepEqual(timerFirst.redirects, [target]);

  const unavailable = browser();
  const withoutVisit = fs.readFileSync(process.argv[3], 'utf8');
  assert.match(withoutVisit, /og:title" content="Public title"/);
  assert.match(withoutVisit, /<noscript><meta http-equiv="refresh"/);
  const onlyFallback = scripts(withoutVisit);
  assert.equal(onlyFallback.length, 1);
  unavailable.run(onlyFallback[0]);
  assert.deepEqual(unavailable.redirects, [target]);
  assert.equal(unavailable.posts.length, 0);
  assert.equal(unavailable.timers.length, 0);
  console.log('  ok   generated JS preserves measurements and redirects once with or without collection');

  const [admin] = scripts(fs.readFileSync(process.argv[4], 'utf8'));
  const status = {};
  const label = {value:'😀'.repeat(255), setCustomValidity(value){this.error = value}, addEventListener(event, fn){this.validate = fn}};
  const address = {value:'https://link.example/short', hidden:true, focus(){}, select(){this.selected = true}};
  const button = {
    parentElement: {querySelector(selector){return selector === '[role=status]' ? status : address}},
    addEventListener(event, fn){this.click = fn}
  };
  const navigator = {clipboard:{writeText(value){assert.equal(value, address.value); return Promise.resolve()}}};
  const title = {...label, value:''}, description = {...label, value:'<script>'};
  const nodes = {'#create-slug input[name=label]':label, '#create-slug input[name=public_title]':title,
    '#create-slug input[name=public_description]':description};
  admin.runInNewContext({document:{querySelector(s){return nodes[s] ??= {}}, querySelectorAll(){return [button]}}, navigator}, {timeout:1000});
  assert.equal(nodes['#preview-title'].textContent, 'Loading…');
  assert.equal(nodes['#preview-description'].textContent, '<script>');
  assert.match(nodes['#preview-hint'].textContent, /title/);
  title.value = '😀'.repeat(120);
  title.validate();
  assert.equal(title.error, '');
  assert.equal(nodes['#title-count'].textContent, '120/120');
  title.value += 'a';
  description.value = '😀'.repeat(301);
  description.validate();
  assert.match(title.error, /120/);
  assert.match(description.error, /300/);
  assert.equal(label.error, '');
  label.value += '😀';
  label.validate();
  assert.match(label.error, /255/);
  await button.click();
  assert.equal(status.textContent, 'Copied');
  assert.equal(address.hidden, true);
  navigator.clipboard.writeText = () => Promise.reject(new Error('denied'));
  await button.click();
  assert.equal(address.hidden, false);
  assert.equal(address.selected, true);
  assert.match(status.textContent, /copy the address/);
  delete navigator.clipboard;
  await button.click();
  assert.equal(address.hidden, false);
  console.log('  ok   admin checks Unicode label length and confirms or falls back from clipboard writes');
})().catch(e=>{console.error(e);process.exitCode=1});
