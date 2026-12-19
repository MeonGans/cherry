'use strict';

async function handle(message) {
  if (message.type==='forget') {
    await chrome.storage.session.remove('pat');
    return;
  }
  const context=message.type==='context';
  const pat=(context && message.token) || (await chrome.storage.session.get('pat')).pat;
  if (!pat) throw Error('Вставте токен із розділу «Налаштування».');
  const endpoint='https://run.cherry.camp/stars/api/human/';
  let response;
  try {
    response=await fetch(endpoint+(context?'context':'sync'),{
      method: context?'GET':'POST', cache:'no-store', credentials:'omit', redirect:'error',
      referrerPolicy:'no-referrer', signal:AbortSignal.timeout(20000),
      headers:{Authorization:'Bearer '+pat, Accept:'application/json','Content-Type':'application/json'},
      body:context?undefined:JSON.stringify(message.packet)
    });
  } catch {
    throw Error('Немає відповіді Stars. Повторіть спробу в цьому вікні.');
  }
  if (!response.ok) throw Error(({
    401:'Введіть чинний токен.',403:'Перевірте право на синхронізацію.',404:'Перевірте клас та семестр.',
    409:'Знімок застарів. Повторіть звірку.',422:'Перевірте склад класу та курси.',429:'Повторіть спробу пізніше.'
  })[response.status] || 'Stars тимчасово недоступний.');
  const data=await response.json();
  if (context && message.token) await chrome.storage.session.set({pat});
  return data;
}

chrome.runtime.onMessage.addListener((message,sender,reply)=>{
  if (sender.id!==chrome.runtime.id || sender.url!==chrome.runtime.getURL('popup.html')
      || !['context','sync','forget'].includes(message?.type)) return false;
  handle(message).then(data=>reply({ok:true,data}),error=>reply({ok:false,error:error.message}));
  return true;
});
