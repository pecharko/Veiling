'use strict';
const assert = require('node:assert/strict');
const path = require('node:path');
const { chromium } = require('playwright');

(async () => {
  const base='http://127.0.0.1:18083';
  const browser=await chromium.launch({executablePath:process.env.PREVIEW_BROWSER_EXECUTABLE || '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',headless:true});
  try {
    for (const width of [390,1440]) {
      const page=await browser.newPage({viewport:{width,height:900}});
      // Inject only the official test widget's browser response. The local PHP server still calls Siteverify.
      await page.route('https://challenges.cloudflare.com/turnstile/v0/api.js*',route=>route.fulfill({
        contentType:'application/javascript', body:"window.turnstile={render(sel){const x=document.createElement('input');x.type='hidden';x.name='cf-turnstile-response';x.value='XXXX.DUMMY.TOKEN.XXXX';document.querySelector(sel).append(x);return 1;},reset(){}}"
      }));
      if (width===390) {
        // Some browsers fall back to PNG when canvas encoding is requested as WebP.
        await page.addInitScript(() => {
          const toBlob = HTMLCanvasElement.prototype.toBlob;
          HTMLCanvasElement.prototype.toBlob = function (callback, type, quality) {
            return toBlob.call(this, callback, type === 'image/webp' ? 'image/png' : type, quality);
          };
        });
        const network=await page.context().newCDPSession(page);
        await network.send('Network.enable');
        await network.send('Network.emulateNetworkConditions',{offline:false,latency:180,downloadThroughput:180000,uploadThroughput:85000});
      }
      await page.goto(base+'/kunstenaar-interesse.php');
      assert.equal(await page.getByRole('link',{name:'Mail ons jouw interesse'}).count(),0);
      assert.equal(await page.locator('.artist-invite-copy > a.front-btn + p a').getAttribute('href'),'mailto:veiling@41lokeren.be');
      await page.getByRole('link',{name:'Maak hier en nu je kunstenaarspagina',exact:true}).click();
      assert.equal(await page.getByRole('link',{name:'Privacy',exact:true}).count(),0);
      assert.equal(await page.getByRole('link',{name:'veiling@41lokeren.be',exact:true}).getAttribute('href'),'mailto:veiling@41lokeren.be');
      await page.waitForFunction(()=>!document.querySelector('#profile-fields').disabled);
      await page.getByRole('link',{name:'← Terug naar interesse voor kunstenaars'}).focus();
      await page.keyboard.press('Tab');
      assert.equal(await page.locator(':focus').getAttribute('name'),'artist_name');
      await page.getByLabel('Kunstenaarsnaam').fill('Testatelier');
      await page.getByLabel('Introductie').fill('Fictieve atelierstudie.');
      for (const id of ['portrait','work1','work2','work3']) {
        assert.equal(await page.locator('#'+id).getAttribute('accept'), 'image/*');
      }
      const fixture=path.resolve(__dirname,'../../catalogus-public/assets/voorbeeld-elise-van-acker-portret.webp');
      for (const id of ['portrait','work1','work2','work3']) await page.locator('#'+id).setInputFiles(fixture);
      // Synthetic 4032×3024 phone photo with EXIF orientation 6 (clockwise portrait).
      const jpeg=await page.evaluate(()=>{
        const canvas=document.createElement('canvas'); canvas.width=4032; canvas.height=3024;
        canvas.getContext('2d').fillRect(0,0,4032,3024);
        return canvas.toDataURL('image/jpeg').split(',')[1];
      });
      const bytes=Buffer.from(jpeg,'base64');
      const orientation=Buffer.from('ffe100224578696600004d4d002a00000008000101120003000000010006000000000000','hex');
      await page.locator('#portrait').setInputFiles({name:'telefoon.jpg',mimeType:'image/jpeg',buffer:Buffer.concat([bytes.subarray(0,2),orientation,bytes.subarray(2)])});
      await page.getByRole('button',{name:'Bekijk mijn pagina'}).click();
      await page.getByRole('button',{name:'Verder bewerken'}).waitFor();
      assert.equal(await page.locator('[data-photo="work3"] img').getAttribute('hidden'),null,await page.locator('[data-photo="work3"] small').textContent());
      assert.equal(await page.locator('.proposal-photo img:visible').count(),4,JSON.stringify(await page.locator('[data-photo]').evaluateAll(nodes=>nodes.map(n=>[n.hidden,n.querySelector('small').textContent,n.querySelector('img').naturalWidth]))));
      const preparedType=await page.locator('[data-photo="work1"] img').evaluate(async img =>
        (await (await fetch(img.src)).blob()).type);
      assert.equal(preparedType,width===390?'image/png':'image/webp');
      const portrait=await page.locator('[data-photo="portrait"] img').evaluate(async im=>{await im.decode();return [im.naturalWidth,im.naturalHeight]});
      assert.deepEqual(portrait,[1350,1800]);
      assert.equal(await page.locator('.artist-brochure-subheading:visible').count(),0);
      assert.equal(await page.locator('.artist-brochure-sheet').getByText('Testatelier').count(),1);
      assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),true);
      await page.getByRole('button',{name:'Verder bewerken'}).click();
      assert.equal(await page.getByLabel('Introductie').inputValue(),'Fictieve atelierstudie.');
      await page.locator('#work2').setInputFiles({name:'werk.heic',mimeType:'image/heic',buffer:Buffer.from('unsupported')});
      await page.locator('[data-photo="work2"] small').filter({hasText:'JPG'}).waitFor();
      assert.equal(await page.locator('[data-photo="work3"] img').getAttribute('hidden'),null,await page.locator('[data-photo="work3"] small').textContent());
      assert.equal(await page.locator('.proposal-photo img:visible').count(),4,JSON.stringify(await page.locator('[data-photo]').evaluateAll(nodes=>nodes.map(n=>[n.hidden,n.querySelector('small').textContent,n.querySelector('img').naturalWidth]))));
      await page.locator('[data-photo="work2"] [data-remove]').click();
      await page.getByRole('button',{name:'Bekijk mijn pagina'}).click();
      assert.equal(await page.locator('.proposal-photo img:visible').count(),3);
      await page.getByLabel('Privé-e-mailadres').fill('ATELIER-DUBBEL@example.invalid');
      const token=page.locator('[name="cf-turnstile-response"]');
      await token.evaluate(el=>{el.value='';});
      const [request] = await Promise.all([
        page.waitForRequest(req => req.method()==='POST' && req.url()===base+'/kunstenaarsformulier.php'),
        page.getByRole('button',{name:'Stuur ter beoordeling'}).click(),
      ]);
      const extension=width===390?'png':'webp';
      assert(request.postDataBuffer().includes(Buffer.from('filename="work1.'+extension+'"')));
      await page.getByRole('alert').filter({hasText:'verlopen'}).waitFor();
      await token.evaluate(el=>{el.value='XXXX.DUMMY.TOKEN.XXXX';});
      await page.getByRole('button',{name:'Stuur ter beoordeling'}).click();
      await page.getByRole('alert').getByRole('link',{name:'veiling@41lokeren.be'}).waitFor();
      console.log('PASS editor, photo recovery, responsive preview, verification recovery and duplicate at '+width+'px');
      await page.close();
    }
  } finally { await browser.close(); }
})().catch(error=>{console.error(error);process.exitCode=1;});
