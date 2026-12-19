// Mutates the disposable browser dataset. Run after "reset browser" with its server up.
const {readFileSync} = require('node:fs');
const {createHmac,randomUUID} = require('node:crypto');
const assert = require('node:assert/strict');
const url = 'http://127.0.0.1:8787';
const state = JSON.parse(readFileSync(__dirname+'/../../storage/stars-test/browser.json','utf8'));
const access = createHmac('sha256',state.key).update('preview').digest('hex');
async function request(path, options={}, status=200) {
    const res = await fetch(url+path,{redirect:'error',...options});
    assert.equal(res.status,status,path);
    return res;
}
async function login(student) {
    const html = await (await request('/',{method:'POST',body:new URLSearchParams({student,access})})).text();
    const match = html.match(/initData:("[^"]+")/);
    assert.ok(match,'missing local data');
    const initData = JSON.parse(match[1]);
    const options = {method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({initData})};
    const {token} = await (await request('/stars/mini/session',options)).json();
    await request('/stars/mini/session',options,401);
    return async (path,body) => (await request('/stars/mini/'+path,{
        method:body?'POST':'GET',body:JSON.stringify(body),
        headers:{Authorization:'Bearer '+token,'Content-Type':'application/json','Idempotency-Key':randomUUID()}
    })).json();
}
(async()=>{
    await request('/stars/admin',{},404);
    await request('/stars/mini/me',{},401);
    await request('/',{method:'POST',body:new URLSearchParams({student:'1',access:'wrong'})},404);
    await request('/assets/stars/mini.js');
    const first = await login('1');
    const second = await login('2');
    const other = await second('me');
    assert.equal(other.name,'Тест 02');
    assert.equal((await first('me')).balance,250);
    const profile = await first('profile');
    assert.equal(profile.items.filter(i=>i.owned).length,12);
    const item = profile.items.find(i=>i.selling && !i.owned);
    await request(item.asset);
    await first('shop',{items:[{item_id:item.item_id,quote:item.quote}],total:item.paid_price,balance:250});
    const {offer} = await first('tickets');
    assert.ok(offer.open);
    await first('exchanges/'+offer.id+'/tickets',{version:offer.version,ticket_price:offer.ticket_price,quantity:1});
    assert.equal((await first('me')).balance,250-item.paid_price-30);
    await first('history');
    await first('fireflies',{});
    assert.deepEqual(await second('me'),other);
    console.log('PASS access, two accounts, session replay, profile, purchase, ticket, history, game');
})().catch(e=>{console.error(e);process.exitCode=1});
