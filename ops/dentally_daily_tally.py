import json,urllib.request,datetime
H={'Authorization':'Bearer x','User-Agent':'KirkcaldyDental'}
S={'Kirkcaldy':'13e36edb-a9bd-4844-8312-9a222246441a','Leven':'ba2869fa-f63e-43b5-82ed-2ba706de4de7','Glenrothes Dental House':'0c135b87-0a89-45fd-83d0-3bf4a82f797e','Kingdom Dental Glenrothes':'ac21baa5-b1d5-43bc-a8d8-820a0806c2fe'}
def g(u): return json.load(urllib.request.urlopen(urllib.request.Request(u,headers=H),timeout=60))
today=datetime.date.today().isoformat()
for n,s in S.items():
  tot=g(f'https://api.dentally.co/v1/patients?site_id={s}&per_page=1')['meta']['total']
  d=g(f'https://api.dentally.co/v1/patients?site_id={s}&per_page=100&created_after={today}T00:00:00Z')
  rows=[p for p in d['patients'] if str(p.get('created_at','')).startswith(today) and p.get('site_id')==s]
  print(f"{n}: total {tot}, added today {len(rows)} (api total {d['meta']['total']})")
