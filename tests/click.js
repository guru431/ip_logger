// Run generated production JavaScript with deterministic browser APIs/timers.
'use strict';
const fs = require('node:fs');
const vm = require('node:vm');
const assert = require('node:assert/strict');
const script = fs.readFileSync(process.argv[2], 'utf8').match(/<script>([\s\S]*?)<\/script>/)[1];
async function scenario(stall) {
  const timers = [], posts = [], redirects = [];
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
    document:{createElement(){return {getContext(type){return type === '2d' ? ctx : gl},toDataURL(){return 'canvas'}}}},
    TextEncoder, Uint8Array, Float32Array,
    crypto:{subtle:{digest(){return stall === 'hash' ? new Promise(()=>{}) : Promise.resolve(new Uint8Array(32).buffer)}}},
    setTimeout(fn, ms){timers.push({fn,ms})},
    location:{replace(url){redirects.push(url)}},
    fetch(url, options){posts.push(JSON.parse(options.body));return Promise.resolve({ok:true})},
    OfflineAudioContext:Audio, devicePixelRatio:1, chrome:{}
  };
  sandbox.window = sandbox;
  vm.runInNewContext(script, sandbox, {timeout:1000});
  const drain = async () => {for(let i=0;i<40;i++) await Promise.resolve()};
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
  assert.ok(fp.tz);
  assert.equal(fp.to, stall ? 1 : undefined);
  if(stall !== 'hash') {
    assert.ok(fp.canvas);
    assert.ok(fp.gpu);
    assert.equal(fp.hl, 0);
    assert.ok(Array.isArray(fp.fonts));
  }
  assert.equal(redirects.length, 1);
  assert.equal(redirects[0], 'https://target.example/?token=TARGET_SECRET');
  timers.find(t=>t.ms===1500).fn();
  assert.equal(redirects.length, 1);
}
(async()=>{
  for (const stall of [null,'audio','hash']) await scenario(stall);
  console.log('  ok   generated JS preserves partial probes and redirects once on success/audio/hash timeout');
})().catch(e=>{console.error(e);process.exitCode=1});
