from pathlib import Path
from playwright.sync_api import sync_playwright
import os
with sync_playwright() as pw:
    browser=pw.chromium.launch(executable_path=os.environ.get('CHROMIUM_PATH'),args=['--no-sandbox'])
    page=browser.new_page()
    hits=[]
    page.route('https://www.google.com/maps?*',lambda route:(hits.append(route.request.url),route.fulfill(status=200,body='Map fixture')))
    page.set_content('<div class="freedomofassembly-map-preview"><button type="button" class="foa-map-load" aria-expanded="false">Show external map</button><p class="foa-map-note">Loading the map connects to the map provider.</p><template class="foa-map-template"><iframe title="Map showing Test venue" src="https://www.google.com/maps?q=test&amp;output=embed" referrerpolicy="no-referrer"></iframe></template></div>')
    page.add_script_tag(path='main/freedomofassembly/assets/js/front.js')
    assert page.locator('iframe').count()==0 and not hits
    with page.expect_request('https://www.google.com/maps?*'):
        page.get_by_role('button',name='Show external map').click()
    assert page.locator('iframe').count()==1 and len(hits)==1
    assert page.get_by_role('button',name='Map loaded').is_disabled()
    assert page.locator('iframe').get_attribute('referrerpolicy')=='no-referrer'
    browser.close()
    print('PASS delayed external map and duplicate-click protection')
