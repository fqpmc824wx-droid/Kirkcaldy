import json,sys,subprocess,urllib.parse,re
S='13e36edb-a9bd-4844-8312-9a222246441a'
def get(path):
    r=subprocess.run(['curl','-s','-m','20','-H','Authorization: Bearer x','-H','User-Agent: KirkcaldyDental','https://api.dentally.co/v1/'+path],capture_output=True,text=True)
    try: return json.loads(r.stdout or '{}')
    except Exception: return {}
def norm(s): return re.sub(r'[^a-z]','',(s or '').lower())
rows=[json.loads(l) for l in open(sys.argv[1]) if l.startswith('{')]
cache={}; out=[]
for r in rows:
    pat=None
    if r['dpid']:
        pat=get('patients/'+str(r['dpid'])).get('patient')
    elif r['phone']:
        ph='0'+r['phone'][3:] if r['phone'].startswith('+44') else r['phone']
        if ph not in cache: cache[ph]=[p for p in get('patients?query='+urllib.parse.quote(ph)).get('patients',[]) if p.get('site_id')==S]
        c=[p for p in cache[ph] if norm(p.get('first_name'))==norm(r['first']) and norm(p.get('last_name'))==norm(r['last'])]
        if len(c)==1: pat=c[0]
    if not pat or pat.get('site_id')!=S or pat.get('archived'): continue
    dob=pat.get('date_of_birth'); dob=None if dob in (None,'','2001-01-01') else dob
    a1=(pat.get('address_line_1') or '').strip() or None; pc=(pat.get('postcode') or '').strip() or None
    u={'pid':r['pid'],'dpid':str(pat['id'])}
    if not r['has_dob'] and dob: u['dob']=dob
    if not r['has_a1'] and a1: u['a1']=a1
    if not r['has_pc'] and pc: u['pc']=pc
    if r['status']!='in_dentally' or len(u)>2: out.append(u)
print(json.dumps(out))
