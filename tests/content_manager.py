"""Integration test against a disposable Beer test server, never a production site."""
import io,json,sys,requests
from PIL import Image
from playwright.sync_api import sync_playwright
base=sys.argv[1]
assert base.startswith('http://127.0.0.1:'), 'loopback only'
password=sys.argv[2]
url=base+'/api/index.php'
s=requests.Session()
def get(action,session=s,**kw): return session.get(url,params={'action':action,**kw},timeout=20)
def post(action,data,token=None):
    return s.post(url,params={'action':action},json=data,headers={'X-CSRF-Token':token or csrf},timeout=20)
assert get('cm-state',requests.Session()).status_code==401
baseline=get('site').json()
assert isinstance(get('availability').json()['periods'],list)
assert baseline['manager']=={'pages':[],'footer':[],'homeBlocks':[]}
r=s.post(url,params={'action':'login'},json={'username':'TestAdmin','password':password},timeout=20);assert r.status_code==200,r.text
csrf=r.json()['csrf']
assert get('billing').json()['connected'] is False
state=get('cm-state').json(); initialrev=state['revision']; draft=state['draft']; title=draft['native']['home_title']
draft['native']['home_title']='Editor Prüftitel'
draft['pages']=[{'id':'p1','slug':'ueber-uns','kind':'page','title':'Über uns','visible':True,'blocks':[{'type':'text','title':'Willkommen','text':'<script>nur Text</script>','media':'','url':''}]}]
draft['footer']=['p1'];draft['homeBlocks']=[{'type':'text','title':'Zusatz','text':'Testinhalt'}]
assert post('cm-save',{'revision':initialrev,'draft':draft},'wrong').status_code==403
r=post('cm-save',{'revision':initialrev,'draft':draft});assert r.status_code==200,r.text
state=r.json(); assert state['hasDraft']
assert get('site').json()==baseline,'draft leaked'
assert post('cm-publish',{'revision':initialrev,'draft':draft}).status_code==409
bad=json.loads(json.dumps(draft));bad['pages'][0]['blocks'][0]={'type':'video','url':'javascript:alert(1)','title':'test'}
assert post('cm-save',{'revision':state['revision'],'draft':bad}).status_code==400
b=io.BytesIO();Image.new('RGB',(90,60),'orange').save(b,'PNG');b.seek(0)
r=s.post(url,params={'action':'cm-upload'},files={'image':('test.png',b,'image/png')},headers={'X-CSRF-Token':csrf},timeout=20);assert r.status_code==201,r.text
media=r.json()['id']
assert get('cm-media',requests.Session(),id=media).status_code==404
assert get('cm-media',id=media).status_code==200
draft['pages'][0]['blocks'].append({'type':'image','media':media,'alt':'Testbild','title':''})
r=post('cm-publish',{'revision':state['revision'],'draft':draft});assert r.status_code==200,r.text
state=r.json();pub=get('site',requests.Session()).json();assert pub['content']['home_title']=='Editor Prüftitel'
assert pub['manager']['footer']==['p1'];assert get('cm-media',requests.Session(),id=media).status_code==200
assert post('cm-media-delete',{'id':media}).status_code==409
assert get('availability').json()['periods']==[]
with sync_playwright() as pw:
    browser=pw.chromium.launch(channel='chrome',headless=True)
    for width,height in [(1280,800),(390,844)]:
        page=browser.new_page(viewport={'width':width,'height':height})
        page.route('**/*',lambda route:route.continue_() if route.request.url.startswith(base) else route.abort())
        errors=[];page.on('pageerror',lambda e: errors.append(str(e)))
        page.goto(base+'/content.html?seite=ueber-uns')
        page.get_by_text('<script>nur Text</script>',exact=True).wait_for()
        assert page.locator('#cm-public-page script').count()==0
        page.goto(base+'/')
        page.get_by_text('Zusatz',exact=True).wait_for();assert page.locator('.footer__links').get_by_text('Über uns',exact=True).count()==1
        assert page.locator('.quick-contact__wa').count()==1
        page.goto(base+'/admin.html#content');page.fill('#username','TestAdmin');page.fill('#password',password);page.locator('#login button.btn--primary').click()
        page.get_by_text('Veröffentlicht',exact=True).wait_for()
        page.locator('[data-admin-tab=pages]').click();page.locator('#cm-pages-list').get_by_text('Über uns',exact=False).wait_for()
        page.locator('[data-admin-tab=media]').click();page.get_by_text('test.png',exact=False).wait_for()
        page.locator('[data-admin-tab=website-settings]').click();assert page.locator('#cm-footer-links').get_by_text('Über uns',exact=True).count()==1
        page.locator('[data-admin-tab=help]').click();assert page.locator('#cm-bell').is_hidden()
        page.locator('[data-admin-tab=billing]').click();page.get_by_text('Die Rechnungsanbindung ist noch nicht eingerichtet.').wait_for()
        assert 'team@chefblick.de' in page.get_by_role('link',name='Vertrag kündigen').get_attribute('href')
        assert page.evaluate('document.documentElement.scrollWidth <= innerWidth+2')
        assert not errors,errors
        page.close()
    browser.close()
# published footer cannot reference hidden page; removing link and page together succeeds.
draft=state['draft'];draft['pages']=[];draft['homeBlocks']=[];draft['native']['home_title']=title
assert post('cm-publish',{'revision':state['revision'],'draft':draft}).status_code==400
draft['footer']=[]
r=post('cm-publish',{'revision':state['revision'],'draft':draft});assert r.status_code==200,r.text
assert post('cm-media-delete',{'id':media}).status_code==200
assert get('site').json()==baseline
assert get('admin').json()['bookings']==[]
print('PASS: existing native data/booking availability; protected session and CSRF; draft isolation; revision conflict; publication; XSS; media visibility/deletion; footer; desktop/mobile UI; billing disconnected and cancellation email. No real data or email.')
