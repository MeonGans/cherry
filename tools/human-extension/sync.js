'use strict';

// Only exact normalized names and explicit course/subgroup assignments qualify.
function prepareSync(context,rows) {
  const normalize=s=>s.normalize('NFC').replace(/[\u200B-\u200D\uFEFF]/g,'')
    .replace(/[‘’ʼ\x60´]/g,"'").replace(/[‐‑–—−]/g,'-').replace(/\s+/g,' ').trim().toLowerCase();
  const {schema,class_id,year_start,term_no,roster_version,config_version,sync_version}=context;
  if (schema!==1 || year_start!==2026 || term_no!==1 || rows.length!==context.students.length)
    throw Error('Звірте склад класу та семестр.');
  const names=new Map(context.students.map(s=>[normalize(s.full_name),s]));
  const disabled=new Set(context.disabled_courses);
  const mapping=[];
  let count=0;
  const students=rows.map(row=>{
    const name=normalize(row.name);
    const match=names.get(name);
    if (!match || names.size!==rows.length-mapping.length) throw Error('Неоднозначне ПІБ у рядку №'+row.no+'.');
    names.delete(name);
    mapping.push('№'+row.no+' · '+match.full_name+' · ID '+match.student_id);
    const expected=new Map(match.courses.map(c=>[c.course_code,c.subgroup]));
    const courses=[];
    for (const cell of row.courses) {
      const code=cell.courseId;
      if (!code) throw Error('Немає коду курсу в рядку №'+row.no+'.');
      if (disabled.has(code)) continue;
      const subgroup=cell.title.match(/\(\s*(\d+)\s*(?:група|підгрупа)\s*\)/iu)?.[1] || '';
      if (courseName(cell.title)==="здоров'я, безпека та добробут" || expected.get(code)!==subgroup)
        throw Error('Звірте налаштування курсу та підгрупи в рядку №'+row.no+'.');
      expected.delete(code);
      const marks=cell.marks.map(mark=>{
        if (mark==='н/а') return 'NA';
        if (!/^(?:[1-9]|1[0-2])$/.test(mark)) throw Error('Невідома позначка.');
        count++;
        return Number(mark);
      });
      courses.push({course_code:code,subgroup,marks});
    }
    if (expected.size || !courses.length) throw Error('Неповний список курсів у рядку №'+row.no+'.');
    return {student_id:match.student_id,courses};
  });
  const packet={schema,run_uuid:crypto.randomUUID(),class_id,year_start,term_no,roster_version,config_version,
    base_version:sync_version,students};
  return {packet,mapping,count};
}
