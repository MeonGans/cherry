function readHuman(request) {
  'use strict';
  // Ця функція виконується в ізольованому світі активної вкладки.
  const clean = s => String(s || '').normalize('NFC').replace(/[\u200B-\u200D\uFEFF]/g,'')
    .replace(/[‘’ʼ`´]/g,"'").replace(/[‐‑–—−]/g,'-').replace(/\s+/g,' ').trim();
  const txt = el => clean(el?.textContent);
  const key = s => clean(s).toLowerCase();
  const get = (el, css) => Array.from(el.querySelectorAll(css));
  const fail = error => ({error});
  const route = location.pathname.replace(/\/+$/, '');
  if (location.origin !== 'https://lms.human.ua' ||
      !/^\/app\/group\/\d+\/analytics\/assessments\/thematic$/.test(route))
    return fail('У HUMAN відкрийте клас 7-Г → Аналітика → Оцінки → Підсумкові.');
  if (request.route && route !== request.route) return fail('Сторінка змінилася. Запустіть перевірку ще раз.');
  const labels = get(document,'.header2__label-bottom, .header3__title').map(txt).filter(Boolean);
  const labelRE = /^7\s*-?\s*г(?:\s+клас)?$/i;
  if (labels.length && !labels.every(n=>labelRE.test(n))) return fail('Перейдіть до класу 7-Г. Перевірку зупинено.');
  const tables = get(document,'reusable-analytics-thematic table.table2__table-element');
  if (tables.length !== 1) return fail('Не вдалося знайти одну таблицю «Підсумкові». Дочекайтеся її завантаження.');
  const rows = Array.from(tables[0].rows);
  const groups = [];
  let current;
  for (const row of rows) {
    const cells = Array.from(row.cells);
    if (!cells.length) continue;
    if (cells[0].tagName === 'TH') {
      const label = cells[1]?.querySelector('.black-blue-color');
      if (!label) return fail('Не вдалося прочитати заголовок учня. Оновіть сторінку HUMAN.');
      const name = key(txt(label));
      const skip = /(?:^|[^\p{L}])с\s*ф\s*н(?=$|[^\p{L}])/u.test(name);
      const controls = get(cells[cells.length - 1],'button use').map(icon => ({
        button:icon.closest('button'), icon:icon.getAttribute('xlink:href') || icon.getAttribute('href') || ''
      })).filter(x => x.icon === '#i_up' || x.icon === '#i_down');
      const control = controls.length === 1 ? controls[0] : null;
      const heads = cells.map(el=>key(txt(el)).replace(/і/g,'i').replace(/\s+/g,' '));
      const indices = heads.map((h,k)=>h==='тематичнi'?k:-1).filter(k=>k>=0);
      const col = indices[0];
      const valid = indices.length===2 && col>=2 && heads[col+1]==='i семестр' &&
        heads[indices[1]+1]==='ii семестр' && indices[1]>col+1;
      current = {name, skip, no:groups.length+1, control, rows:[], valid, col,
        open:control?.icon==='#i_up', closed:control?.icon==='#i_down'};
      groups.push(current);
    } else if (cells[0].tagName === 'TD' && current) {
      current.rows.push(cells);
    } else return fail('Знайдено рядок без заголовка учня. Повторіть перевірку після завантаження.');
  }
  if (!groups.length) return fail('Список порожній. Зачекайте, доки HUMAN завантажить учнів.');
  const roster = groups.map(g=>[g.name,g.skip]).sort((a,b)=>a[0]<b[0]?-1:a[0]>b[0]?1:0);
  const stamp = JSON.stringify(roster);
  if (request.stamp && request.stamp !== stamp) return fail('Список учнів змінився під час перевірки. Почніть знову.');
  const members = groups.filter(g=>!g.skip);
  const names = members.map(g=>g.name);
  const duplicates = names.length - new Set(names).size;
  const unknown = members.filter(g=>g.name.split(' ').filter(t=>/\p{L}/u.test(t)).length<2).length;
  const info = {total:groups.length, skipped:groups.length-members.length, members:members.length,
    unique:new Set(names.filter(Boolean)).size, duplicates, unknown,
    opened:members.filter(g=>g.open && g.rows.length && g.valid).length};
  const base = {route,stamp,info};
  if (unknown || duplicates) return {...base,error: 'Неоднозначні ПІБ. Повторів — '+duplicates+', нерозпізнаних — '+unknown+'. Звірте список вручну.'};
  const publicRow = g=>({no:g.no, name:g.name, open:g.open, closed:g.closed, count:g.rows.length, valid:g.valid});
  if (request.mode==='open') {
    if (info.total!==31 || info.members!==30 || info.skipped!==1)
      return {...base,error:'Склад класу відрізняється від 31 / 1 СФН / 30 учасників. Звірте список.'};
    if (!labels.length && !members.some(g=>g.rows.some(c=>/^7\s*-?\s*г\s+/i.test(txt(c[1]?.querySelector('.bem-user__name'))))))
      return fail('Щоб підтвердити клас, відкрийте один рядок вручну й повторіть перевірку.');
    const g = members.find(g=>g.name===request.name);
    if (!g) return fail('Рядок учня зник. Перевірте список.');
    if (g.open) return {...base,clicked:false};
    const b = g.control?.button;
    if (!g.closed || g.rows.length || !b || b.type!=='button' || b.disabled ||
        b.getAttribute('aria-disabled')==='true' || !b.isConnected || !b.getClientRects().length)
      return fail('Не вдалося безпечно розгорнути рядок №'+g.no+'. Відкрийте його вручну.');
    b.click();
    return {...base,clicked:true};
  }
  function readCourse(cells, col) {
    const label = cells[1]?.querySelector('.bem-user__name');
    const title = txt(label);
    const href = label?.closest('a')?.getAttribute('href') || '';
    const courseId = href.match(/^(?:https:\/\/lms\.human\.ua)?\/app\/group\/(\d+)\/?(?:[?#].*)?$/)?.[1] || '';
    const cell = cells[col];
    if (!title || !cell || cells.some(c=>c.colSpan!==1)) return {title,courseId,marks:[],broken:true};
    const tags = get(cell,'ng-universal-assessment');
    const badges = get(cell,'.badge__item');
    const marks = badges.map(b=>key(txt(b)).replace(/\s*\/\s*/g,'/'));
    const broken = (tags.length>0 && tags.some(t=>get(t,'.badge__item').length!==1)) ||
      (tags.length>0 && tags.length!==badges.length) || (!badges.length && !!txt(cell));
    return {title,courseId,marks,broken};
  }
  function snapshot(g) {
    const row = publicRow(g);
    if (g.valid && g.open) row.courses = g.rows.map(c=>readCourse(c,g.col));
    return row;
  }
  if (request.mode==='sample') {
    const g = members.find(x=>x.name===request.name);
    return g ? {...base,row:snapshot(g)} : fail('Зник рядок учня. Почніть знову.');
  }
  return {...base,rows:members.map(request.mode==='read'?snapshot:publicRow)};
}
