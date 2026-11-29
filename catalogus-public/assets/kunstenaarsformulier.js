(() => {
  const form = document.querySelector('#proposal');
  const review = document.querySelector('#review');
  const feedback = document.querySelector('#feedback');
  const retry = document.querySelector('#retry');
  const photos = new Map();
  const revisions = new Map();
  let processing = Promise.resolve();
  let submitting = false;
  let widget;
  let script;
  const error = text => { feedback.textContent = text; };
  const missingCheck = () => {
    error('De menscontrole is niet beschikbaar. Probeer opnieuw of mail het veilingteam.');
    retry.hidden = false;
  };
  function loadCheck() {
    retry.hidden = true;
    if (!form.dataset.sitekey) return missingCheck();
    if (window.turnstile) {
      if (widget !== undefined) { window.turnstile.reset(widget); return; }
      widget = window.turnstile.render('#human', {
        sitekey: form.dataset.sitekey, action: 'kunstenaarsformulier', language: 'nl',
        'error-callback': missingCheck, 'expired-callback': () => {
          error('De menscontrole is verlopen. Start ze opnieuw.'); retry.hidden=false;
        }
      });
      return;
    }
    script?.remove();
    script = document.createElement('script');
    script.src = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit';
    script.onload = loadCheck;
    script.onerror = missingCheck;
    document.head.append(script);
  }
  retry.onclick = loadCheck;
  async function optimize(file) {
    const url = URL.createObjectURL(file);
    const img = new Image();
    try {
      img.src = url;
      await img.decode(); // Image rendering includes EXIF orientation.
      const scale = Math.min(1,1800/Math.max(img.naturalWidth,img.naturalHeight));
      const canvas=document.createElement('canvas');
      canvas.width=Math.max(1,Math.round(img.naturalWidth*scale));
      canvas.height=Math.max(1,Math.round(img.naturalHeight*scale));
      canvas.getContext('2d').drawImage(img,0,0,canvas.width,canvas.height);
      for (const quality of [.88,.75,.6,.45]) {
        const blob = await new Promise(resolve => canvas.toBlob(resolve,'image/webp',quality));
        if (blob && blob.size<=1500000) return blob;
      }
      throw new Error();
    } finally { URL.revokeObjectURL(url); }
  }
  document.querySelectorAll('[data-photo]').forEach(slot => {
    const key=slot.dataset.photo, picker=slot.querySelector('input'), img=slot.querySelector('img');
    const remove=slot.querySelector('[data-remove]'), status=slot.querySelector('small');
    picker.onchange = () => {
      const file=picker.files[0];
      if (!file) return;
      picker.value='';
      const rev=(revisions.get(key)||0)+1;
      revisions.set(key,rev);
      status.textContent='Foto verkleinen…';
      processing=processing.then(async () => {
        try {
          if (!/\.(jpe?g|png|webp|heic|heif)$/i.test(file.name) && !['image/jpeg','image/png','image/webp','image/heic','image/heif'].includes(file.type)) throw new Error();
          const blob=await optimize(file);
          if (rev!==revisions.get(key)) return;
          if (photos.has(key)) URL.revokeObjectURL(img.src);
          photos.set(key,blob);
          img.src=URL.createObjectURL(blob);
          img.hidden=false; remove.hidden=false; status.textContent='Foto klaar.';
        } catch {
          if (rev===revisions.get(key)) status.textContent='Foto niet verwerkt. Kies JPG, PNG of WebP. Deel een HEIC-foto als JPG wanneer je browser ze niet kan openen.';
        }
      });
    };
    remove.onclick=()=>{
      revisions.set(key,(revisions.get(key)||0)+1);
      URL.revokeObjectURL(img.src); img.removeAttribute('src'); img.hidden=true;
      photos.delete(key); remove.hidden=true; status.textContent='Foto verwijderd.'; picker.focus();
    };
  });
  function edit() {
    form.classList.remove('previewing'); review.hidden=true;
    form.querySelectorAll('[data-photo],.artist-brochure-links,.artist-brochure-subheading').forEach(el=>el.hidden=false);
    form.elements.artist_name.focus();
  }
  document.querySelector('#edit').onclick=edit;
  document.querySelector('#preview').onclick=async()=>{
    await processing;
    if (!form.elements.artist_name.reportValidity()) return;
    for (const link of form.querySelectorAll('[data-link]')) {
      const input=form.elements[link.dataset.link], raw=input.value.trim();
      link.hidden=!raw;
      if (!raw) continue;
      let href=raw.startsWith('www.')?'https://'+raw:raw;
      if (input.name==='artist_instagram_url') {
        const match=/^(?:@|https:\/\/(?:www\.)?instagram\.com\/)([a-zA-Z0-9._]{1,30})\/?$/.exec(raw);
        href=match?'https://www.instagram.com/'+match[1]+'/':'';
      }
      try {
        const url=new URL(href);
        if (!['http:','https:'].includes(url.protocol) || url.username || url.password) throw new Error();
        link.href=url.href;
      } catch { error('Controleer de link bij '+(input.name==='artist_url'?'Website.':'Instagram.')); input.focus(); return; }
    }
    form.querySelectorAll('[data-text]').forEach(el=>{el.textContent=form.elements[el.dataset.text].value.trim();el.hidden=!el.textContent;});
    form.querySelector('.artist-brochure-subheading').hidden=!form.elements.artist_slogan.value.trim();
    form.querySelector('.artist-brochure-links').hidden=![...form.querySelectorAll('[data-link]')].some(el=>!el.hidden);
    form.querySelectorAll('[data-photo]').forEach(el=>el.hidden=!photos.has(el.dataset.photo));
    error(''); form.classList.add('previewing'); review.hidden=false;
    form.querySelector('article').scrollIntoView(); document.querySelector('#edit').focus({preventScroll:true});
    loadCheck();
  };
  document.querySelector('#profile-fields').disabled=false;
  document.querySelector('#preview').disabled=false;
  form.onsubmit=async e=>{
    e.preventDefault();
    if (review.hidden || submitting) return;
    submitting=true;
    const submit=form.querySelector('[type=submit]'); submit.disabled=true;
    error('Je voorstel wordt verstuurd…');
    try {
      const data=new FormData(form);
      for (const [key,blob] of photos) data.append(key,blob,key+'.webp');
      const response=await fetch(form.action,{method:'POST',headers:{'X-Artist-Proposal':'1'},body:data});
      const result=await response.json();
      if (result.ok) {
        form.hidden=true;
        const receipt=document.querySelector('#receipt'); receipt.hidden=false; receipt.focus();
      } else {
        if (result.field && !['human','email'].includes(result.field)) edit();
        (form.elements[result.field] || document.getElementById(result.field))?.focus();
        error(result.error);
        if (result.duplicate) {
          const mail=document.createElement('a'); mail.href='mailto:veiling@41lokeren.be'; mail.textContent='veiling@41lokeren.be';
          feedback.replaceChildren(result.error.split(mail.textContent)[0],mail,'.');
        }
        if (widget!==undefined) window.turnstile.reset(widget);
      }
    } catch { error('Versturen is niet bevestigd. Je invoer blijft hier beschikbaar. Controleer je verbinding en probeer opnieuw.'); if(widget!==undefined) window.turnstile.reset(widget); }
    finally { submitting=false; submit.disabled=false; }
  };
})();
