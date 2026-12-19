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

test('first visible thematic respects pending subgroups and preserves mandatory courses', () => {
  const {prepareSync} = vm.runInNewContext(read('scoring.js')+read('sync.js')+'\n({prepareSync})',{crypto});
  const core={course_code:'100',subgroup:''};
  const one={course_code:'101',subgroup:'1'}, two={course_code:'102',subgroup:'2'};
  const context={schema:1,year_start:2026,term_no:1,disabled_courses:[],
    students:[[core,one],[core,two],[core],[core]].map((courses,i)=>({
      student_id:i+1,full_name:'Student '+i,courses,
      pending_courses:i===2?[{...one,other_codes:['102']}]:[]
    }))};
  const cell=({course_code,subgroup})=>({courseId:course_code,
    title:subgroup?'7-Г ('+subgroup+' група) Інформатика':'7-Г Математика',marks:['10']});
  const rows=context.students.map((s,i)=>({no:i+1,name:s.full_name,courses:s.courses.map(cell)}));
  assert.equal(prepareSync(context,rows).additions.length,0);
  rows[2].courses.push(cell(two));
  assert.throws(()=>prepareSync(context,rows),/підгрупи/);
  rows[2].courses[1]={...cell(one),marks:[]};
  assert.equal(prepareSync(context,rows).additions.length,0);
  rows[2].courses[1]=cell(one);
  rows[3].courses.push(cell(two));
  const {packet,additions}=prepareSync(context,rows);
  assert.equal(additions.length,2);
  assert.equal(packet.students[2].courses[1].subgroup,'1');
  assert.equal(packet.students[3].courses[1].subgroup,'2');
  rows[3].courses.push(cell(two));
  assert.throws(()=>prepareSync(context,rows),/Повтор/);
  rows[3].courses.pop();
  rows[3].courses[1].courseId='999';
  assert.throws(()=>prepareSync(context,rows),/Невідомий курс/);
  rows[3].courses.pop();
  context.students[2].courses.push(one);
  context.students[2].pending_courses=[];
  rows[2].courses.pop();
  assert.throws(()=>prepareSync(context,rows),/Неповний/);
});
