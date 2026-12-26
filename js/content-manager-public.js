const el=(tag,text='',cls='')=>{const n=document.createElement(tag);n.textContent=text;if(cls)n.className=cls;return n};
const pageURL=slug=>'content.html?seite='+encodeURIComponent(slug);
const mediaURL=id=>'api/index.php?action=cm-media&id='+encodeURIComponent(id);
export function managerBlocks(blocks,host){
  for(const b of blocks||[]){
    const div=el('div','','container cm-public-block');div.style.padding='1rem 0';
    if(b.title)div.append(el('h2',b.title));
    if(b.type==='heading')div.append(el('h2',b.text));
    if(b.type==='text'){const p=el('p',b.text);p.style.whiteSpace='pre-line';div.append(p)}
    if(b.type==='image'){const img=document.createElement('img');img.src=mediaURL(b.media);img.alt=b.alt;img.loading='lazy';img.style.maxWidth='100%';img.style.height='auto';div.append(img)}
    if(b.type==='video'){const a=el('a',b.title||'Video extern öffnen','btn');a.href=b.url;a.target='_blank';a.rel='noopener noreferrer';div.append(a)}
    host.append(div);
  }
}
function link(text,href){const a=el('a',text);a.href=href;return a}
export function renderManager(site){
  const m=site?.manager;if(!m)return;
  const pages=m.pages||[];const footer=document.querySelector('.footer__links');
  if(footer){
    footer.querySelectorAll('[data-cm-link]').forEach(x=>x.remove());
    for(const id of m.footer||[]){const p=pages.find(x=>x.id===id);if(!p)continue;const a=link(p.title,pageURL(p.slug));a.dataset.cmLink='1';footer.append(a)}
    if(pages.some(x=>x.kind==='post')){const a=link('Blog',pageURL('blog'));a.dataset.cmLink='1';footer.append(a)}
  }
  if(document.body.classList.contains('home-page')&&m.homeBlocks?.length){
    document.getElementById('cm-home-public')?.remove();
    const host=el('section','','section');host.id='cm-home-public';managerBlocks(m.homeBlocks,host);document.querySelector('.footer')?.before(host);
  }
  const main=document.getElementById('cm-public-page');if(!main)return;
  main.replaceChildren();
  const slug=new URLSearchParams(location.search).get('seite');
  if(slug==='blog'){
    document.title='Blog – '+site.content.business_name;
    main.append(el('h1','Blog'));for(const post of pages.filter(p=>p.kind==='post')){const p=el('p');p.append(link(post.title,pageURL(post.slug)));main.append(p)}
    return;
  }
  const p=pages.find(x=>x.slug===slug);
  if(!p){main.append(el('h1','Seite nicht gefunden.'),link('Zur Startseite','index.html'));return;}
  document.title=p.title+' – '+site.content.business_name;main.append(el('h1',p.title));managerBlocks(p.blocks,main);
}
