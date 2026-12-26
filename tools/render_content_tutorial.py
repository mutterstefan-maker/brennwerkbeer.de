"""Record the actual Brennwerk manager on a disposable loopback test server.
Usage: python tools/render_content_tutorial.py http://127.0.0.1:PORT SYNTHETIC_PASSWORD MODEL OUTPUT
"""
from pathlib import Path
import sys,tempfile,wave,subprocess,io
import imageio_ffmpeg
from piper import PiperVoice
from piper.config import SynthesisConfig
from PIL import Image,ImageDraw,ImageFont
from playwright.sync_api import sync_playwright
base,password,model,output=sys.argv[1:];assert base.startswith('http://127.0.0.1:')
output=Path(output);voice=PiperVoice.load(model);ff=imageio_ffmpeg.get_ffmpeg_exe()
def run(*a):subprocess.run([ff,'-hide_banner','-loglevel','error','-y',*map(str,a)],check=True)
font=ImageFont.truetype('C:/Windows/Fonts/segoeui.ttf',27)
bold=ImageFont.truetype('C:/Windows/Fonts/segoeuib.ttf',27)
scenes=[]
with tempfile.TemporaryDirectory() as td:
  work=Path(td)
  with sync_playwright() as pw:
    browser=pw.chromium.launch(channel='chrome',headless=True)
    page=browser.new_page(viewport={'width':1280,'height':750},device_scale_factor=1,color_scheme='dark')
    page.route('**/*',lambda r:r.continue_() if r.request.url.startswith(base) else r.abort())
    page.goto(base+'/admin.html#content');page.fill('#username','TestAdmin');page.fill('#password',password);page.locator('#login button.btn--primary').click();page.get_by_text('Veröffentlicht',exact=True).wait_for()
    def click(sel):page.locator(sel).click();page.wait_for_timeout(250)
    def shot(title,speech,focus=None):
      if focus:page.locator(focus).scroll_into_view_if_needed()
      page.wait_for_timeout(250)
      raw=Image.open(io.BytesIO(page.screenshot())).convert('RGB')
      frame=Image.new('RGB',(1280,828),'#24354a');frame.paste(raw,(0,55))
      d=ImageDraw.Draw(frame);d.text((20,9),'ChefBlick · '+title,font=bold,fill='white');d.text((20,797),'Aufnahme aus einer isolierten Übungsumgebung',font=font,fill='white')
      if focus:
        box=page.locator(focus).bounding_box()
        if box:d.rectangle((box['x']-3,box['y']+52,box['x']+box['width']+3,box['y']+box['height']+58),outline='#ff9d21',width=4)
      out=work/f'frame{len(scenes)}.png';frame.save(out);scenes.append((out,speech))
    shot('Startseite und Inhalte','In der Inhaltsverwaltung bearbeitest du die vorhandenen Texte, Preise und Kontaktangaben. Die bisherigen Buchungsfunktionen bleiben unverändert.','#site-form')
    click('[data-admin-tab=pages]');click('#cm-new-page');page.locator('#cm-page-edit input').first.fill('Über uns');page.locator('#cm-page-edit input[type=checkbox]').check()
    shot('Seiten und Blog','Hier kannst du eine neue Seite oder einen Blogbeitrag anlegen. Gib einen Titel und eine eigene Seitenadresse ein und aktiviere die Sichtbarkeit.','#cm-page-edit')
    page.locator('#cm-page-edit select').first.select_option('text');page.locator('#cm-page-edit button').filter(has_text='Block hinzufügen').click();page.locator('#cm-page-edit textarea').fill('Willkommen in unserer Übungsseite.')
    shot('Inhaltsblöcke','Füge Überschriften, Texte, Bilder oder Videolinks als Inhaltsblöcke hinzu. Nutze die Pfeile oder ziehe einen Block, um seine Reihenfolge zu ändern.','#cm-page-edit .cm-block')
    click('#cm-save');page.get_by_text('Entwurf gespeichert.',exact=True).wait_for()
    shot('Entwurf speichern','Ein gespeicherter Entwurf verändert die öffentliche Website nicht. Über die Blockvorschau kontrollierst du deinen Inhalt.','#cm-actions')
    click('[data-admin-tab=media]');pic=work/'beispiel.png';Image.new('RGB',(120,80),'orange').save(pic);page.locator('#cm-upload').set_input_files(str(pic));page.get_by_text('Bild hochgeladen.',exact=True).wait_for()
    shot('Mediathek','Lade freigegebene Bilder in die Mediathek hoch. Anschließend kannst du sie im Bildblock auswählen. Das Paketlimit wird oben angezeigt.','#cm-upload')
    click('[data-admin-tab=website-settings]');page.locator('#cm-footer-pick').select_option(label='Über uns');click('#cm-footer-add')
    shot('Footer bearbeiten','In Website Einstellungen kannst du eigene Seiten mit der Fußzeile verknüpfen. Bestehende Rechtstexte werden geschützt.','#cm-footer-links')
    page.on('dialog',lambda dialog:dialog.accept());click('#cm-publish');page.get_by_text('Inhalte veröffentlicht.',exact=True).wait_for()
    shot('Veröffentlichen','Wenn alles passt, veröffentliche die Änderungen. Zum Entfernen einer verlinkten Seite entfernst du erst den Footer Link.','#cm-publish')
    click('[data-admin-tab=calendar]');shot('Belegung und Buchungen','Die Belegungskalender, Reservierungen und Anhängerdaten bleiben weiterhin in der vertrauten Buchungsverwaltung.','#calendar')
    click('[data-admin-tab=billing]');page.get_by_text('Die Rechnungsanbindung ist noch nicht eingerichtet.').wait_for()
    shot('Meine Rechnungen','Meine Rechnungen zeigt den Verbindungsstatus. Sobald der Kunde zugeordnet wurde, sind dort seine Rechnungen abrufbar. Die Vertragskündigung ist über die dort angegebene E Mail Adresse möglich.','#billing-status')
    click('[data-admin-tab=help]');shot('Hilfe und Versionshinweise','Eine Glocke zeigt neue Funktionen an. Unter Hilfe und Anleitung findest du die aktuellen Bedienhinweise und dieses Video.','#cm-help-video')
    browser.close()
  clips=[]
  for i,(frame,speech) in enumerate(scenes):
    wav=work/f'voice{i}.wav'
    with wave.open(str(wav),'wb') as w:voice.synthesize_wav(speech,w,syn_config=SynthesisConfig(length_scale=1.0,noise_scale=.55,noise_w_scale=.65))
    with wave.open(str(wav),'rb') as w:duration=w.getnframes()/w.getframerate()+.4
    clip=work/f'clip{i}.mp4';run('-loop','1','-i',frame,'-i',wav,'-t',f'{duration:.3f}','-vf','fps=20,format=yuv420p','-c:v','libx264','-preset','ultrafast','-crf','25','-c:a','aac','-b:a','112k','-af','apad','-ar','48000',clip);clips.append(clip)
  listing=work/'clips.txt';listing.write_text('\n'.join("file '"+p.as_posix()+"'" for p in clips),encoding='utf-8')
  run('-f','concat','-safe','0','-i',listing,'-c','copy','-movflags','+faststart',output)
  run('-i',output,'-f','null','-')
  print('PASS:',len(scenes),'actual UI screenshots and German narration; full decode OK')
