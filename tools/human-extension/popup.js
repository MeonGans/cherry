'use strict';

function initPopup() {
  const byId = id=>document.getElementById(id);
  const show = (id,visible)=>{byId(id).hidden=!visible;};
  const set = (id,text)=>{byId(id).textContent=text;};
  const num = n=>n.toLocaleString('uk-UA');
  const delay = ms=>new Promise(done=>setTimeout(done,ms));
  let active=null;
  let packet=null;
  const resetSync=()=>{
    packet=null;
    show('confirm',false);
    show('reviewLink',false);
    set('mapping','');
    set('result','');
  };
  async function service(message) {
    const reply=await chrome.runtime.sendMessage(message);
    if (!reply?.ok) throw Error(reply?.error || 'Перевірте з’єднання зі Stars.');
    return reply.data;
  }
  function status(message,style='') {
    byId('status').className=style;
    set('status',message);
    show('status',true);
  }
  function update(info,label) {
    set('human',info.total);
    set('sfn',info.skipped);
    set('people',info.members);
    set('opened',info.opened+' / '+info.members);
    show('numbers',true);
    byId('progress').value=info.opened;
    status(label+'…');
  }
  function render(r) {
    update(r.info,'Завершено');
    if (!r.verified) {
      status('Неповні дані. Підсумок класу не показано.','warn');
      set('issues',r.issues.slice(0,6).join('\n')+(r.issues.length>6?'\nІнших зауважень — '+(r.issues.length-6)+'.':''));
      show('problem',true);
      return;
    }
    const a=r.active;
    status(r.reference?'Дві перевірки збіглися зі зразком 17.12.2026':'Дані стабільні. Є відмінності від зразка.',''+(r.reference?'ok':'warn'));
    set('stars',num(a.total)+' ★');
    set('grades',num(a.n));
    set('base',num(a.base));
    set('gain','+'+num(a.progress));
    set('streak','+'+num(a.bonus));
    set('math','Із '+num(r.all.n)+' оцінок виключено '+num(r.excluded)+' зі «Здоров’я». Н/А окремо — '+r.all.na+'.');
    set('roster','Унікальних ПІБ — '+r.info.unique+'. Рядків предметів — '+r.subjects+'. Різних кодів курсів — '+r.courses+'. «Здоров’я» знайдено у '+r.withHealth+' учнів.');
    set('compare','З усіма курсами було б '+num(r.all.total)+' ★. Різниця — '+num(r.all.total-a.total)+' ★. За прогрес і серію враховано порядок оцінок на екрані.');
    set('note',r.notes.join(' '));
    byId('review').open=!r.reference;
    const body=byId('studentRows');
    for (const s of r.students) {
      const tr=document.createElement('tr');
      for (const val of [s.no,s.count,s.active.n,s.active.base,s.active.progress,s.active.bonus,s.active.total]) {
        const td=document.createElement('td');
        td.textContent=num(val);
        tr.append(td);
      }
      body.append(tr);
    }
    show('results',true);
  }
  async function start(auto, sync=false) {
    if (active) return;
    resetSync();
    const control=new AbortController();
    active=control;
    for(const id of ['start','buttons','results','problem','numbers']) show(id,false);
    byId('byStudent').open=false;
    byId('progress').value=0;
    byId('studentRows').replaceChildren();
    set('issues','');
    show('busy',true);
    show('stop',true);
    set('stop','Зупинити');
    status('Відкриваю таблицю HUMAN…');
    try {
      const [tab]=await chrome.tabs.query({active:true,currentWindow:true});
      if (!tab?.id || !tab.url?.startsWith('https://lms.human.ua/'))
        throw new Error('Відкрийте вкладку lms.human.ua з підсумковими оцінками 7-Г.');
      const send=async request=>{
        try {
          const [frame]=await chrome.scripting.executeScript({target:{tabId:tab.id},func:readHuman,args:[request]});
          return frame?.result;
        } catch {
          throw new Error('Не вдалося прочитати активну вкладку HUMAN. Оновіть сторінку й повторіть перевірку.');
        }
      };
      const token=byId('token').value.trim();
      byId('token').value='';
      const context=sync ? await service({type:'context',token}) : null;
      const report=await collectClass({auto,send,signal:control.signal,update,wait:delay,context});
      const prepared=context && report.verified ? prepareSync(context,report.rows) : null;
      render(report);
      if (prepared) {
        packet=prepared.packet;
        set('mapping',prepared.mapping.join('\n'));
        const extra=prepared.additions.length ? '\nНові курси учнів · '+prepared.additions.length+'\n'+prepared.additions.join('\n') : '';
        set('packet','До надсилання · '+prepared.count+' тематичних. ПІБ залишаться у браузері.'+extra);
        show('confirm',true);
      }
    } catch (e) {
      status(control.signal.aborted?'Перевірку зупинено. Відкриті рядки залишилися на сторінці.':e.message,control.signal.aborted?'warn':'bad');
    } finally {
      active=null;
      show('busy',false);
      show('stop',false);
      show('buttons',true);
    }
  }
  byId('auto').addEventListener('click',()=>start(true));
  byId('manual').addEventListener('click',()=>start(false));
  byId('prepare').onclick=()=>start(true,true);
  byId('forget').onclick=async()=>{
    active?.abort();
    resetSync();
    byId('token').value='';
    await service({type:'forget'});
    set('result','Токен видалено з цього браузера.');
  };
  byId('send').onclick=async()=>{
    if (!packet || active) return;
    const submitted=packet;
    byId('send').disabled=true;
    try {
      const response=await service({type:'sync',packet:submitted});
      if (packet!==submitted) return;
      resetSync();
      set('result',(response.status==='preview'?'Попередній розрахунок. ':'Синхронізацію завершено. ')+
         'Зараховано учням · '+response.credited_count+'. Без змін · '+response.unchanged_count+'. На перевірці · '+response.review_count+'.');
      byId('reviewLink').href='https://run.cherry.camp/stars/admin/learning?run='+encodeURIComponent(new URL(response.review_url).searchParams.get('run'));
      show('reviewLink',true);
    } catch(e) {
      set('result',e.message);
    } finally {
      byId('send').disabled=false;
    }
  };
  byId('stop').addEventListener('click',()=>{
    active?.abort();
    set('stop','Зупиняю…');
  });
  window.addEventListener('pagehide',()=>active?.abort());
}

initPopup();
