// Offline layout checks for the actual Stars portrait renderer. Requires Playwright and Chrome.
const {chromium} = require('playwright');
const assert = require('node:assert/strict');
const {resolve} = require('node:path');
const {pathToFileURL} = require('node:url');
const root = resolve(__dirname, '../..');
const url = path => pathToFileURL(resolve(root, path)).href;
const release = 'docs/Stars_Design_Release_1.0/';
const catalog = require(resolve(root, release + 'catalog.json'));

(async () => {
    const browser = await chromium.launch({channel:'chrome',headless:true});
    try {
        const page = await browser.newPage({viewport:{width:390,height:800}});
        await page.goto(url(release + 'checks/Scenarios.html'));
        await page.evaluate(() => {
            document.head.replaceChildren();
            document.body.replaceChildren();
            document.documentElement.dataset.theme = 'night';
            document.body.className = 'orbit';
        });
        await page.addStyleTag({path:resolve(root, 'public/assets/stars/mini.css')});
        await page.addScriptTag({path:resolve(root, 'public/assets/stars/portrait.js')});
        const assets = catalog.items.map(i => ({...i,asset:url(release + i.path)}));
        const n = await page.evaluate(async items => {
            const select = slot => items.filter(i => i.slot === slot).map(i => i.asset);
            const bg = items.find(i => i.effect_key === 'mars').asset;
            const box = document.createElement('div');
            box.id = 'test';
            document.body.append(box);
            const near = (n,value) => Math.abs(n - value) < .04;
            let count = 0;
            for (const width of [320,360]) {
                box.style.width = width + 'px';
                for (const avatar of select('avatar')) {
                    for (const frame of select('frame')) {
                        starsArt.compose(box,{avatar,frame,background:bg,effect_key:'mars'});
                        await Promise.all([...box.querySelectorAll('img')].map(img => img.decode()));
                        const rect = box.getBoundingClientRect();
                        const medal = box.querySelector('.medal').getBoundingClientRect();
                        const cut = getComputedStyle(box.querySelector('.cut'));
                        if (!near(rect.width,width) || !near(rect.height,width / 2) ||
                            !near(medal.width,width * .48) || !near(medal.height,medal.width) ||
                            !near(medal.x - rect.x,width * .26) || !near(medal.y - rect.y,width * .01) ||
                            !cut.clipPath.startsWith('circle(39.4531') ||
                            box.querySelectorAll('.medal img').length !== 2 ||
                            box.querySelectorAll('.fx i').length > 10) throw Error('Invalid portrait geometry ' + JSON.stringify({rect, medal, mask:cut.clipPath}));
                        count++;
                    }
                }
            }
            for (const missing of ['avatar','background','frame']) {
                const look = {avatar:select('avatar')[0],frame:select('frame')[0],background:bg};
                delete look[missing];
                starsArt.compose(box,look);
                if (box.querySelectorAll('img').length !== 2 || !near(box.querySelector('.medal').getBoundingClientRect().width,172.8))
                    throw Error('Missing layer changed geometry');
            }
            starsArt.compose(box,{background:bg,effect_key:'mars'});
            return count;
        },assets);
        assert.equal(n,456);
        await page.waitForFunction(() => !document.querySelector('.look').classList.contains('offscreen'));
        const fx = page.locator('.fx');
        const motion = () => fx.locator('i').first().evaluate(i => getComputedStyle(i).animationPlayState);
        assert.equal(await motion(),'running');
        await page.locator('.look').evaluate(el => el.style.marginTop = '1100px');
        await page.waitForFunction(() => document.querySelector('.look').classList.contains('offscreen'));
        assert.equal(await motion(),'paused');
        await page.locator('.look').evaluate(el => el.style.marginTop = '0');
        await page.waitForFunction(() => !document.querySelector('.look').classList.contains('offscreen'));
        await page.evaluate(() => document.documentElement.classList.add('paused'));
        assert.equal(await motion(),'paused');
        await page.evaluate(() => document.documentElement.classList.remove('paused'));
        assert.equal(await motion(),'running');
        await page.emulateMedia({reducedMotion:'reduce'});
        assert.equal(await fx.isVisible(),false);
        await page.emulateMedia({reducedMotion:'no-preference'});
        await page.evaluate(() => document.documentElement.classList.add('still'));
        assert.equal(await fx.isVisible(),false);
        console.log('OK · 19 × 12 portraits at 320 and 360 px, three missing layers, motion controls');
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
