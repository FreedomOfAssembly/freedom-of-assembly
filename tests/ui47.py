from playwright.sync_api import sync_playwright
from pathlib import Path
with sync_playwright() as pw:
 b=pw.chromium.launch(executable_path=__import__('os').environ.get('CHROMIUM_PATH'),args=['--no-sandbox'])
 p=b.new_page(viewport={'width':390,'height':840});errors=[];p.on('pageerror',lambda e:errors.append(e))
 for name in ['setup-tickets','fixture-admin_event_settings']:
  p.set_content(Path('tests/'+name+'.html').read_text())
  p.add_style_tag(path='main/freedomofassembly/assets/css/admin.css')
  p.add_script_tag(path='main/freedomofassembly/assets/js/setup.js')
  if name.startswith('setup'):
   for mode in ['ticket','none','rsvp','ticket']:
    p.select_option('[name=foa_mode]',mode,force=True,timeout=2000)
    assert p.locator('.foa-ticket-options').evaluate('el=>el.hidden')==(mode!='ticket')
   print('PASS ticket fields')
  else:
   p.select_option('[name=pick_place]','place-1',force=True,timeout=2000)
   p.eval_on_selector('#foa-use-place','el=>el.click()')
   print(errors,p.locator('[name=venue]').input_value(timeout=2000))
   assert p.locator('[name=venue]').input_value()=='New Hall'
   assert 'google.com/maps' in p.locator('[name=maps_url]').input_value()
   print('PASS location')
 assert not errors,errors
