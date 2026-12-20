// Run generated production JavaScript with deterministic browser APIs/timers.
'use strict';
const fs = require('node:fs');
const vm = require('node:vm');
const assert = require('node:assert/strict');
const html = fs.readFileSync(process.argv[2], 'utf8');
const scripts = input => Array.from(input.matchAll(/<script>([\s\S]*?)<\/script>/g), m => new vm.Script(m[1]));
const target = 'https://target.example/?token=TARGET_SECRET';
const [fallback, main] = scripts(html);
assert.match(html, /<a href="https:\/\/target.example\/\?token=TARGET_SECRET" id="continue">/);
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
  return {timers, posts, redirects, run, link};
}
const drain = async () => {for(let i=0;i<40;i++) await Promise.resolve()};
async function scenario(stall, touch) {
  const {timers, posts, redirects, run} = browser(stall, touch);
  run(fallback);
  run(main);
  await drain();
  if (stall) {
    assert.equal(posts.length, 0);
    timers.find(t=>t.ms===1000).fn();
    await drain();
  }
  assert.equal(posts.length, 1);
  const fp = posts[0].fp;
  assert.equal(fp.scr[0], 1920);
  assert.equal(fp.cores, 8);
  assert.equal(fp.touch, touch ?? null);
  assert.equal(fp.dpr, touch === undefined ? null : 0);
  assert.ok(fp.tz);
  assert.equal(fp.to, stall ? 1 : undefined);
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
  admin.runInNewContext({document:{querySelector(){return label}, querySelectorAll(){return [button]}}, navigator}, {timeout:1000});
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
