# Disposable, blank local lab only. This writes demo data. Run from the project root with Playwright Chromium, PH_OWNER_EMAIL and PH_SETUP_KEY.
import os,secrets
from playwright.sync_api import sync_playwright
with sync_playwright() as w:
 b=w.chromium.launch(headless=True)
 p=b.new_page(viewport={'width':1260,'height':800});p.set_default_timeout(2000)
 url='http://127.0.0.1:8080/'
 def go(page):p.goto(url+page+'.php')
 def shot(n):p.screenshot(path='evidence/'+n+'.png')
 def post(sel,n='',**data):
  f=p.locator('form'+sel).first
  for k,v in data.items():
   el=f.locator('[name="'+k+'"]').first
   if el.evaluate('e=>e.tagName')=='SELECT':el.select_option(v)
   else:el.fill(v)
  if n:
   f.scroll_into_view_if_needed();shot(n)
  with p.expect_navigation():f.evaluate('e=>e.requestSubmit()')
  print(p.url.split('/')[-1],p.locator('body').inner_text()[-130:])
 pw=secrets.token_urlsafe(16)
 go('register');shot('setup')
 post('',business='River Street',name='Demo Owner',email=os.environ['PH_OWNER_EMAIL'],password=pw,key=os.environ['PH_SETUP_KEY'])
 assert p.request.get(url+'register.php').status==403
 post('',email=os.environ['PH_OWNER_EMAIL'],password=pw)
 go('partners')
 a=':has([value="new_login"])'
 new=dict(name='Demo Partner',email='partner@example.test',share_percent='35')
 post(a,'partner',**new)
 link=p.locator('#activation').input_value()
 post(a,**new);assert 'already registered' in p.locator('body').inner_text()
 post(a,name='Other',email='other@example.test',share_percent='80');assert '100%' in p.locator('body').inner_text()
 main=p;p=b.new_page(viewport={'width':1260,'height':800});p.set_default_timeout(2000)
 p.goto(link);post('',password=pw)
 post('',email=new['email'],password=pw);assert 'dashboard' in p.url
 shot('partnerHome')
 go('partners');assert not p.locator('[value=new_login]').count()
 assert p.request.post(url+'partners.php',form=dict(action='new_login',csrf=p.locator('[name=csrf]').first.input_value(),**new)).status==403
 p.goto(link);post('',password=pw);assert 'expired' in p.locator('body').inner_text()
 p=main
 go('accounts');post(':has(#account-name)',name='Bank',type='bank',opening_balance='0')
 go('transactions')
 for typ,amt,cat in [('income','10000','Retail'),('expense','800','Delivery')]:
  post(':has(#entry-type)','cash'+typ,type=typ,amount=amt,category=cat,account_id='1')
 shot('cash')
 go('transfers')
 post(':has(#entry-from_account)','move',from_account='1',to_account='2',amount='2000')
 shot('moved')
 post(':has(#entry-from_account)',from_account='1',to_account='1',amount='500')
 assert 'different accounts' in p.locator('body').inner_text()
 shot('failed')
 go('suppliers');post(':has(#supplier-name)',name='Delta Textiles')
 post(':has(#invoice-no)','invoice',supplier_id='1',invoice_no='DT-01',invoice_date='2026-01-02',due_date='2026-01-10',**{'description[]':'Cotton','quantity[]':'10','unit_cost[]':'300'})
 post(':has([value=pay])','pay',amount='1200',account_id='1')
 shot('paid')
 go('dashboard');shot('home')
 go('lab')
 for i in range(1,7):p.locator('#q'+str(i)).screenshot(path='evidence/q%d.png'%i)
 assert '32000' in p.locator('#q4').inner_text()
 assert '1800' in p.locator('#q6').inner_text()
 print('PASS')
