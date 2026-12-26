"""Compare public desktop and mobile pixels against original Git revision with identical API payload."""
import subprocess,sys,requests,io,json
from PIL import Image,ImageChops
from playwright.sync_api import sync_playwright
base=sys.argv[1];assert base.startswith('http://127.0.0.1:')
baseline=requests.get(base+'/api/index.php?action=site').json()
baseline['manager']={'pages':[],'footer':[],'homeBlocks':[]}
original={name:subprocess.check_output(['git','show','9d0febe:'+name]) for name in ['index.html','js/main.js','js/site-content.js']}
def screenshot(browser,old,width,height):
    p=browser.new_page(viewport={'width':width,'height':height},reduced_motion='reduce')
    def route(r):
        url=r.request.url
        if not url.startswith(base):return r.abort()
        if 'api/index.php?action=site' in url:return r.fulfill(json=baseline)
        path=url[len(base):].split('?')[0].lstrip('/') or 'index.html'
        if old and path in original:return r.fulfill(body=original[path],content_type='text/html' if path.endswith('.html') else 'text/javascript')
        r.continue_()
    p.route('**/*',route);p.goto(base+'/');p.wait_for_timeout(2500)
    p.evaluate("document.querySelectorAll('video').forEach(v=>v.pause());document.querySelectorAll('.logo-intro').forEach(x=>x.remove());document.querySelectorAll('script').forEach(x=>x.remove());")
    p.add_style_tag(content='*,*::before,*::after{animation:none!important;transition:none!important;scroll-behavior:auto!important}')
    p.evaluate("async()=>{await document.fonts.ready;for(const img of document.images)img.loading='eager';await Promise.allSettled([...document.images].map(img=>img.decode()));}")
    p.wait_for_timeout(1000)
    pix=p.screenshot(full_page=True,animations='disabled')
    dom=p.locator('body').inner_html()
    p.close()
    return Image.open(io.BytesIO(pix)).convert('RGB'),dom
with sync_playwright() as pw:
    browser=pw.chromium.launch(channel='chrome',headless=True)
    for width,height in [(1280,800),(390,844)]:
        a,ad=screenshot(browser,True,width,height);b,bd=screenshot(browser,False,width,height)
        assert a.size==b.size,(a.size,b.size)
        diff=ImageChops.difference(a,b)
        assert ad==bd,'Public DOM differed from baseline'
        bbox=diff.getbbox()
        changed=sum(1 for rgb in diff.getdata() if max(rgb)>20)
        percent=100*changed/(a.width*a.height)
        print('PASS: identical public DOM and dimensions',width,height,a.size,'pixel delta >20:',round(percent,4),'%')
        assert percent<1.0,('visible layout difference',width,bbox,percent)
    browser.close()
