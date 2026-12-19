'use strict';

function courseScore(marks) {
  const scale = [0,1,1,1,2,2,2,3,3,4,6,7,10];
  let high = 0, run = 0, series = false, base = 0, progress = 0, n = 0, na = 0;
  for (const m of marks) {
    if (m==='н/а') { na++; continue; }
    const grade = Number(m);
    if (!Number.isInteger(grade) || grade<1 || grade>12) throw new Error('Невідома оцінка');
    n++;
    base += scale[grade];
    if (!high) high = grade;
    else if (grade-high >= 2) {
      progress += grade-high >= 4 ? 4 : 2;
      high = grade;
    }
    run = grade >= 10 ? run+1 : 0;
    if (run >= 3) series = true;
  }
  return {n,na,base,progress,series};
}

function sumScores(list) {
  const out = {n:0,na:0,base:0,progress:0,bonus:0,total:0};
  for (const e of list) {
    for (const k of ['n','na','base','progress']) out[k] += e[k];
    if ('series' in e) out.bonus = Math.max(out.bonus,e.series ? 5 : 0);
    else out.bonus += e.bonus;
  }
  out.total = out.base + out.progress + out.bonus;
  return out;
}

function courseName(title) {
  const parsed = title.toLowerCase().match(/^7\s*-?\s*г\s+(?:\(\s*\d+\s*(?:група|підгрупа)\s*\)\s*)?(.+)$/);
  if (!parsed) return '';
  return parsed[1].replace(/\s*\(\s*\d+\s*(?:група|підгрупа)\s*\)$/,'').trim()
    .replace(/\s*,\s*/g,', ').replace(/[“”«»]/g,'"');
}

function analyze(data,context=null) {
  const health = "здоров'я, безпека та добробут";
  const info = data.info;
  const notes = [], issues = [], students = [], absentIT = [], empty = [];
  const catalog = new Set(), ids = new Map();
  let subjects = 0, withHealth = 0, byId = 0;
  if (info.total!==31 || info.skipped!==1 || info.members!==30 || info.unique!==30)
    issues.push('Звірте склад класу. Очікуємо 31 учня, 1 СФН і 30 різних учасників.');
  const hidden = data.rows.filter(r=>!r.open || !r.count || !r.valid);
  if (hidden.length) issues.push('Немає відкритої таблиці або заголовків семестрів у рядках № '+hidden.map(r=>r.no).join(', ')+'.');
  for (const r of data.rows) {
    if (!r.open || !r.valid || !r.count) continue;
    const scores = [], enabled = [], seen = new Set(), rowIds = new Set();
    const problem = message => issues.push('Рядок №'+r.no+'. '+message);
    for (const c of r.courses) {
      subjects++;
      const subject = courseName(c.title);
      if (!subject) { problem('Не підтверджено клас 7-Г у назві предмета.'); continue; }
      if (seen.has(subject) || (c.courseId && rowIds.has(c.courseId))) {
        problem('Повтор предмета або підгрупи.'); continue;
      }
      catalog.add(subject);
      seen.add(subject);
      if (c.courseId) {
        byId++;
        rowIds.add(c.courseId);
        if (ids.has(c.courseId) && ids.get(c.courseId)!==subject) problem('Код курсу має різні назви.');
        ids.set(c.courseId,subject);
      }
      if (c.broken || c.marks.some(m=>!(/^(?:[1-9]|1[0-2]|н\/а)$/u.test(m)))) {
        problem('Невідома позначка або неповна клітинка «Тематичні».'); continue;
      }
      if (!c.marks.length) empty.push(r.no);
      const score = courseScore(c.marks);
      scores.push(score);
      if (subject===health) withHealth++;
      else enabled.push(score);
    }
    if (!context && !seen.has(health)) problem('Не знайдено виключений курс «Здоров’я, безпека та добробут».');
    if (!context && seen.size===15 && !seen.has('інформатика')) absentIT.push(r.no);
    else if (!context && seen.size!==16) problem('Перевірте кількість предметів ('+seen.size+').');
    students.push({no:r.no,count:seen.size,all:sumScores(scores),active:sumScores(enabled)});
  }
  if (!context && catalog.size>16) issues.push('Перелік предметів відрізняється від зразка 7-Г.');
  if (absentIT.length===1) notes.push('У рядку №'+absentIT[0]+' є 15 предметів. Відсутня інформатика, як у контрольному прикладі.');
  if (absentIT.length>1) issues.push('Інформатика відсутня в кількох учнів. Звірте завантаження курсів.');
  if (empty.length) notes.push('Порожніх клітинок — '+empty.length+'. Перевірте, чи HUMAN завантажив оцінки.');
  if (byId<subjects) notes.push('Не всі курси мають видимі коди. Назви перевірено окремо.');
  const all = sumScores(students.map(s=>s.all)), active = sumScores(students.map(s=>s.active));
  const excluded = all.n - active.n;
  const verified = !issues.length && students.length===30 && (context!==null || withHealth===30);
  const reference = verified && subjects===479 && all.n===1093 && all.total===4712 &&
    active.n===882 && active.base===3424 && active.progress===104 && active.bonus===45 && !empty.length;
  if (verified && !reference) notes.push('Підсумок відрізняється від зразка за 17.12.2026. Перевірте зміни в журналі.');
  return {info,subjects,courses:ids.size,withHealth,students,all,active,excluded,notes,issues,verified,reference};
}

async function collectClass({auto,send,signal,update,wait,context=null}) {
  // Кожне натискання замовляє відкрите вікно розширення окремо.
  function checkStop() {
    if (signal.aborted) throw new Error('Перевірку зупинено. Уже відкриті рядки залишилися відкритими.');
  }
  let route,stamp;
  async function call(mode,name) {
    checkStop();
    const result = await send({mode,route:route||'',stamp:stamp||'',name:name||''});
    checkStop();
    if (!result || result.error) {
      if (result?.info) update(result.info,'Звірте склад класу');
      throw new Error(result?.error || 'HUMAN не повернув даних. Оновіть сторінку.');
    }
    route=result.route;
    stamp=result.stamp;
    return result;
  }
  // During sync, prepareSync checks the exact per-student list after two stable reads.
  const minimum=context ? Math.max(1, Math.min(...context.students.map(s=>s.courses.length))) : 15;
  const first = await call('roster');
  const i=first.info;
  update(i,'Перевіряю список');
  if (auto && (i.total!==31 || i.skipped!==1 || i.members!==30 || i.unique!==30))
    throw new Error('Виявлено інший склад класу. Потрібно 31 учня, з них 1 СФН і 30 учасників. Звірте список або перевірте відкриті рядки.');
  if (auto) {
    for (const row of first.rows) {
      checkStop();
      if (row.open && row.valid && row.count>=minimum) continue;
      if (!row.open) {
        if (!row.closed) throw new Error('Не знайдено стрілку в рядку №'+row.no+'. Відкрийте його вручну.');
        const state=await call('open',row.name);
        update(state.info,'Відкриваю рядок №'+row.no);
      }
      let last='', ready=false;
      for (let tries=0;tries<48;tries++) {
        await wait(tries===0 ? 130 : 250);
        const state=await call('sample',row.name);
        const r=state.row;
        update(state.info,'Чекаю на предмети в рядку №'+r.no);
        if (r.open && r.valid && r.count>=minimum && r.courses.every(c=>!c.broken)) {
          const fingerprint=JSON.stringify(r.courses);
          if (last===fingerprint) { ready=true; break; }
          last=fingerprint;
        } else last='';
      }
      if (!ready) throw new Error('HUMAN не завантажив таблицю в рядку №'+row.no+'. Розгорніть його вручну й повторіть перевірку.');
    }
  }
  let previous='';
  for (let tries=0;tries<8;tries++) {
    const snapshot=await call('read');
    update(snapshot.info,'Звіряю ПІБ, предмети та порядок оцінок');
    const fingerprint=JSON.stringify(snapshot.rows.map(({name,open,valid,courses,count})=>
      [name,open,valid,count,courses]).sort((a,b)=>a[0]<b[0]?-1:a[0]>b[0]?1:0));
    if (previous===fingerprint) {
      const report=analyze(snapshot,context);
      if (auto && report.info.opened!==30) throw new Error('Під час завантаження частина рядків закрилася. Звірте список у HUMAN.');
      if (report.verified) report.rows = snapshot.rows;
      return report;
    }
    previous=fingerprint;
    await wait(560);
  }
  throw new Error('Дані змінюються. Дочекайтеся завершення завантаження та повторіть перевірку.');
}
