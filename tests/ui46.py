from playwright.sync_api import sync_playwright
from pathlib import Path
import fitz
a=Path('main/freedomofassembly/assets').resolve()
with sync_playwright() as pw:
 b=pw.chromium.launch(executable_path=__import__('os').environ.get('CHROMIUM_PATH'),args=['--no-sandbox'])
 p=b.new_page();p.on('pageerror',lambda e:print('ERROR',e))
 def js(x):p.add_script_tag(path=str(a/x))
 cfg='data-foa-display=\'{"desktop":6,"mobile":3,"tablet":4,"agenda":1,"today":"2027-01-01"}\''
 p.set_content('<div class="foa-hub foa-hub-calendar" '+cfg+'>'+''.join(f'<a href="#event" data-day="2027-0{n}-10"><time>Date</time><span>Community gathering</span></a>' for n in [1,1,1,2])+'</div><div class="foa-hub foa-hub-cards" '+cfg+'>'+('<article>Test</article>'*10)+'</div>')
 p.add_style_tag(path=str(a/'css/hub.css'));js('js/hub.js')
 assert p.locator('article:visible').count()==6
 assert p.locator('.foa-agenda a').count()==3
 p.get_by_text('Next ›').click();assert p.locator('.foa-agenda a').count()==1
 p.set_viewport_size({'width':380,'height':800});p.wait_for_timeout(150)
 assert p.locator('article:visible').count()==3 and not p.locator('.foa-month-grid').is_visible()
 p.get_by_text('Load more events').click();assert p.locator('article:visible').count()==6
 print('PASS desktop/mobile, calendar navigation and load more')
 p.set_content('<section id="pass" style="--brand:#163d47"><small>Admission</small><h1>Assembly Open House</h1><p>Alex Sample</p><p>January 17, 2027</p><div id="qr"></div><strong id="code">ABCDE12345ABCDE12345</strong></section><button id="download">PDF</button>')
 for path in ['vendor/qrcode.js','vendor/jspdf.umd.min.js','js/pass.js','vendor/jsQR.js']:js(path)
 with p.expect_download(timeout=3000) as dl:p.locator('#download').click()
 doc=fitz.open(dl.value.path(),filetype='pdf')
 assert 'Alex Sample' in doc[0].get_text()
 import base64
 data=base64.b64encode(doc[0].get_pixmap(matrix=fitz.Matrix(2,2)).tobytes()).decode()
 result=p.evaluate("""async src=>{let i=new Image;i.src=src;await i.decode();let c=document.createElement('canvas');c.width=i.width;c.height=i.height;let ctx=c.getContext('2d');ctx.drawImage(i,0,0);return jsQR(ctx.getImageData(0,0,i.width,i.height).data,i.width,i.height)?.data}""",'data:image/png;base64,'+data)
 assert result=='ABCDE12345ABCDE12345',result
 print('PASS QR recovered from rendered PDF')
 b.close()
