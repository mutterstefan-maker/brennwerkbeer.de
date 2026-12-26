// Content manager, using the existing authenticated admin API and booking session.
const el=(tag,text='',cls='')=>{const n=document.createElement(tag);n.textContent=text;if(cls)n.className=cls;return n};
const button=(text,fn,cls='btn')=>{const b=el('button',text,cls);b.type='button';b.onclick=fn;return b};
const mediaURL=id=>'api/index.php?action=cm-media&id='+encodeURIComponent(id);
const $=id=>document.getElementById(id);
export function createManager(api,notify) {
  let state=null,files=[],selected='home',dirty=false;
  const form=$('site-form'), contentPanel=$('cm-content'), actions=$('cm-actions');
  contentPanel.prepend(form); // put the existing native forms in the new editor; no rewrite of public DOM
  form.querySelector('button[type="submit"],button.btn--lg')?.remove();
  const nativeFields=()=>Object.fromEntries(new FormData(form));
  const setNative=n=>Object.entries(n).forEach(([k,v])=>{if(form.elements.namedItem(k))form.elements.namedItem(k).value=v});
  const change=()=>{dirty=true;$('cm-state-label').textContent='Ungespeicherte Änderungen';};
  form.addEventListener('input',change);
  form.onsubmit=e=>e.preventDefault();
  const goTab=tab=>document.querySelector('[data-admin-tab="'+tab+'"]').click();
  async function load(force=false){
    if(state&&!force)return;
    const [s,m]=await Promise.all([api('cm-state'),api('cm-media-list')]);state=s;files=m.files;dirty=false;setNative(state.draft.native);draw();
  }
  async function save(publish=false){
    if(!state)return;
    state.draft.native=nativeFields();
    if(!form.reportValidity())return;
    if(publish&&!confirm('Änderungen jetzt auf der Website veröffentlichen? Die bestehenden Buchungsfunktionen bleiben unverändert.'))return;
    await pending(async()=>{state=await api(publish?'cm-publish':'cm-save',{revision:state.revision,draft:state.draft});dirty=false;setNative(state.draft.native);draw();notify(publish?'Inhalte veröffentlicht.':'Entwurf gespeichert.');});
  }
  function pending(fn){return Promise.resolve().then(fn).catch(e=>{notify(e.message,true);});}
  function input(label,value,onchange,{type='text',multiline=false}={}){
    const l=el('label',label),n=document.createElement(multiline?'textarea':'input');if(!multiline)n.type=type;else n.rows=4;
    if(type==='checkbox')n.checked=!!value;else n.value=value??'';
    n.oninput=()=>{onchange(type==='checkbox'?n.checked:n.value);change()};l.append(n);return l;
  }
  function move(arr,i,dir){const j=i+dir;if(j<0||j>=arr.length)return;[arr[i],arr[j]]=[arr[j],arr[i]];change();draw();}
  function blocks(container,arr){
    container.replaceChildren(el('h3','Inhaltsblöcke'));const select=document.createElement('select');
    for(const [kind,name] of Object.entries({heading:'Überschrift',text:'Text',image:'Bild',video:'Videolink'}))select.append(new Option(name,kind));
    container.append(select,button('Block hinzufügen',()=>{if(arr.length>=state.limits.blocks){notify('Maximal 40 Blöcke.',true);return;}arr.push({type:select.value,title:'',text:'',alt:'',media:files[0]?.id||'',url:''});change();draw();}));
    arr.forEach((b,i)=>{
      const card=el('div','','cm-block'),tools=el('div','','actions');
      card.draggable=true;card.ondragstart=e=>{e.dataTransfer.effectAllowed='move';e.dataTransfer.setData('text/plain',String(i));};card.ondragover=e=>e.preventDefault();card.ondrop=e=>{e.preventDefault();const from=Number(e.dataTransfer.getData('text/plain'));if(Number.isInteger(from)&&from>=0&&from<arr.length&&from!==i){const [row]=arr.splice(from,1);arr.splice(i,0,row);change();draw();}};
      card.append(el('strong',({heading:'Überschrift',text:'Text',image:'Bild',video:'Videolink'})[b.type]||b.type));
      tools.append(button('↑',()=>move(arr,i,-1)),button('↓',()=>move(arr,i,1)),button('Entfernen',()=>{arr.splice(i,1);change();draw()},'btn btn--danger'));card.append(tools);
      card.append(input('Titel (optional)',b.title,v=>b.title=v));
      if(b.type==='text'||b.type==='heading') card.append(input('Inhalt',b.text,v=>b.text=v,{multiline:b.type==='text'}));
      if(b.type==='video'){card.append(input('YouTube- oder Vimeo-Link',b.url,v=>b.url=v,{type:'url'}),el('small','Externer Link; es lädt kein Player ohne Klick.'));}
      if(b.type==='image'){
        const l=el('label','Mediendatei'),sel=document.createElement('select');sel.append(new Option('Bild auswählen',''));
        files.forEach(f=>sel.append(new Option(f.name,f.id)));sel.value=b.media||'';sel.onchange=()=>{b.media=sel.value;change();draw();};l.append(sel);card.append(l,input('Alternativtext',b.alt,v=>b.alt=v));
        if(b.media){const img=document.createElement('img');img.src=mediaURL(b.media);img.alt=b.alt||'';img.className='cm-thumb';card.append(img);}
      }
      container.append(card);
    });
  }
  function draw(){
    if(!state)return;const d=state.draft;$('cm-state-label').textContent=dirty?'Ungespeicherte Änderungen':state.hasDraft?'Gespeicherter Entwurf':'Veröffentlicht';
    $('cm-version').textContent='Version '+state.version;$('cm-quota').textContent='Starter · '+(1+d.pages.filter(p=>p.kind==='page').length)+' / '+state.limits.pages+' Seiten · '+d.pages.filter(p=>p.kind==='post').length+' / '+state.limits.posts+' Blogbeiträge · '+files.length+' / '+state.limits.media+' Medien · '+(files.reduce((sum,f)=>sum+Number(f.size),0)/1048576).toFixed(1)+' / 100 MB';
    blocks($('cm-home-blocks'),d.homeBlocks);
    const list=$('cm-pages-list');list.replaceChildren();
    d.pages.forEach(p=>{const row=el('div','','cm-list-row');row.append(el('span',p.title+' · '+(p.kind==='post'?'Blog':'Seite')+' · '+(p.visible?'sichtbar':'ausgeblendet')),button('Bearbeiten',()=>{selected=p.id;draw()}),button('Löschen',()=>{if(d.footer.includes(p.id)){notify('Öffne Website-Einstellungen und entferne den zugehörigen Footer-Link.',true);goTab('website-settings');return;}if(confirm('Seite aus dem Entwurf entfernen?')){d.pages=d.pages.filter(x=>x.id!==p.id);selected='home';change();draw();}},'btn btn--danger'));list.append(row)});
    const edit=$('cm-page-edit');edit.replaceChildren();const p=d.pages.find(x=>x.id===selected);
    if(p){edit.append(input('Titel',p.title,v=>p.title=v),input('Seitenadresse (slug)',p.slug,v=>p.slug=v),input('Auf Website sichtbar',p.visible,v=>p.visible=v,{type:'checkbox'}));const div=el('div');edit.append(div);blocks(div,p.blocks);}
    const links=$('cm-footer-links');links.replaceChildren();
    d.footer.forEach((id,i)=>{const page=d.pages.find(x=>x.id===id);const row=el('div','','cm-list-row');row.append(el('span',page?.title||id),button('↑',()=>move(d.footer,i,-1)),button('↓',()=>move(d.footer,i,1)),button('Entfernen',()=>{d.footer.splice(i,1);change();draw()}));links.append(row);});
    const pick=$('cm-footer-pick');pick.replaceChildren(new Option('Seite wählen',''));d.pages.filter(p=>!d.footer.includes(p.id)).forEach(p=>pick.append(new Option(p.title,p.id)));
    const med=$('cm-media-list');med.replaceChildren();
    files.forEach(f=>{const row=el('div','','cm-list-row'),img=document.createElement('img');img.src=mediaURL(f.id);img.alt='';img.className='cm-thumb';row.append(img,el('span',f.name+' ('+Math.ceil(f.size/1024)+' KB)'),button('Löschen',()=>{if(!confirm('Diese Mediendatei löschen?'))return;pending(async()=>{if([...state.draft.homeBlocks,...state.draft.pages.flatMap(p=>p.blocks)].some(b=>b.media===f.id))throw Error('Das Bild wird noch in deinem Entwurf verwendet.');await api('cm-media-delete',{id:f.id});files=(await api('cm-media-list')).files;draw();});},'btn btn--danger'));med.append(row)});
  }
  function addPage(kind){
    if(!state)return;const d=state.draft,limit=kind==='page'?state.limits.pages-1:state.limits.posts;if(d.pages.filter(p=>p.kind===kind).length>=limit){notify('Paketgrenze erreicht.',true);return;}
    const id=crypto.randomUUID().replace(/-/g,'');d.pages.push({id,slug:(kind==='post'?'beitrag-':'seite-')+id.slice(0,8),kind,title:kind==='post'?'Neuer Beitrag':'Neue Seite',visible:false,blocks:[]});selected=id;change();draw();
  }
  $('cm-new-page').onclick=()=>addPage('page');$('cm-new-post').onclick=()=>addPage('post');
  $('cm-footer-add').onclick=()=>{const id=$('cm-footer-pick').value;if(id&&state){state.draft.footer.push(id);change();draw()}};
  $('cm-upload').onchange=e=>{const f=e.target.files[0];if(!f)return;pending(async()=>{const data=new FormData();data.append('image',f);await api('cm-upload',data);files=(await api('cm-media-list')).files;draw();notify('Bild hochgeladen.');});e.target.value='';};
  $('cm-save').onclick=()=>save();$('cm-publish').onclick=()=>save(true);
  $('cm-reload').onclick=()=>{if(!dirty||confirm('Ungespeicherte Änderungen verwerfen?'))pending(()=>load(true))};
  $('cm-preview').onclick=()=>{if(!state)return;const p=state.draft.pages.find(x=>x.id===selected);const box=$('cm-preview-box');box.replaceChildren(el('h2',p?.title||nativeFields().home_title));for(const b of (p?.blocks||state.draft.homeBlocks)){if(b.title)box.append(el('h3',b.title));if(b.text)box.append(el(b.type==='heading'?'h3':'p',b.text));if(b.type==='image'&&b.media){const img=document.createElement('img');img.src=mediaURL(b.media);img.alt=b.alt;box.append(img)}if(b.type==='video')box.append(el('p',b.url));}box.hidden=false;box.scrollIntoView({block:'start'});};
  $('cm-preview-close').onclick=()=>{$('cm-preview-box').hidden=true};
  const version='0.6.3',seen='beer-manager-help-version';const bell=$('cm-bell');try{bell.hidden=localStorage.getItem(seen)===version}catch{}
  document.querySelector('[data-admin-tab="help"]').addEventListener('click',()=>{try{localStorage.setItem(seen,version)}catch{}bell.hidden=true;});
  // The host refreshes booking/admin data frequently. Never override an editor draft.
  window.addEventListener('beforeunload',event=>{if(dirty){event.preventDefault();event.returnValue='';}});
  return {load:()=>pending(()=>load()),hasState:()=>state!==null};
}
