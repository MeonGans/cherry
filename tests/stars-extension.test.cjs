const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const read = file => fs.readFileSync(path.join(__dirname,'../tools/human-extension',file),'utf8');
const fixture = require('../docs/Stars2.0/fixtures/human.synthetic.json');

test('0.4 retains mark order and excludes all disabled subgroups locally', () => {
  const {prepareSync,courseScore} = vm.runInNewContext(read('scoring.js')+read('sync.js')+
    '\n({prepareSync,courseScore})',{crypto});
  const rows = fixture.students.map(({student_id,courses}, i) => ({
    no:i+1,name:'synthetic '+student_id,
    courses:[...courses.map(c=>({courseId:c.course_code,title:'7-Г '+c.course_code,
      marks:c.marks.map(m=>m==='NA'?'н/а':String(m))})),
      {courseId:'OFF',title:"7-Г ("+(i%2+1)+" група) Здоров'я, безпека та добробут",
       marks:Array(i===0?8:7).fill('10')}]
  }));
  const ctx = {...fixture,sync_version:fixture.base_version,disabled_courses:['OFF'],
    students:fixture.students.map(s=>({...s,full_name:'Synthetic '+s.student_id}))};
  const {packet,count}=prepareSync(ctx,rows.reverse());
  assert.equal(rows.flatMap(s=>s.courses.flatMap(c=>c.marks)).filter(m=>m!=='н/а').length,1093);
  assert.equal(count,882);
  assert.deepEqual(JSON.parse(JSON.stringify(packet.students)).reverse(),fixture.students);
  assert.equal(courseScore([6,7,8]).progress,2);
  assert.equal(courseScore([8,7,6]).progress,0);
  assert.throws(()=>prepareSync(ctx,[rows[0],...rows.slice(0,-1)]));
  rows[0].name='Unknown';
  assert.throws(()=>prepareSync(ctx,rows));
});

test('worker allows only popup messages and two HTTPS endpoints, without cookies', async () => {
  const manifest = JSON.parse(read('manifest.json'));
  assert.deepEqual(manifest.host_permissions,['https://run.cherry.camp/stars/api/human/*']);
  assert.ok(read('popup.js').includes('https://run.cherry.camp/stars/admin/learning?run='));
  let listener;
  const calls=[], storage={};
  const url='chrome-extension://test/popup.html';
  const chrome={runtime:{id:'test',getURL:()=>url,onMessage:{addListener:fn=>listener=fn}},
    storage:{session:{set:obj=>Object.assign(storage,obj),get:()=>storage,remove:key=>delete storage[key]}}};
  vm.runInNewContext(read('worker.js'),{chrome,AbortSignal,fetch:async (uri,params)=>{
    calls.push([uri,params]);
    return {ok:true,json:async()=>({})};
  }});
  const sender={id:'test',url};
  assert.equal(listener({type:'context'},{...sender,url:'https://lms.human.ua/'}),false);
  assert.equal(listener({type:'publish'},sender),false);
  const send = message => new Promise(resolve=>listener(message,sender,resolve));
  const token=crypto.randomUUID();
  assert.ok((await send({type:'context',token})).ok);
  assert.ok((await send({type:'sync',packet:fixture})).ok);
  assert.ok((await send({type:'forget'})).ok);
  assert.ok(!(await send({type:'context'})).ok);
  assert.deepEqual(calls.map(([url,p])=>[url,p.method]),[
    ['https://run.cherry.camp/stars/api/human/context','GET'],['https://run.cherry.camp/stars/api/human/sync','POST']
  ]);
  for (const [url,params] of calls) {
    assert.equal(params.credentials,'omit');
    assert.equal(params.redirect,'error');
    assert.ok(params.headers.Authorization==='Bearer '+token);
    assert.ok(!JSON.stringify([url,params.body]).includes(token));
  }
});
