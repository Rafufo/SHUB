
const $ = id => document.getElementById(id);
let selected = null;
let selectedDocument = null;
let canUpload = false;
let selectedCase = null;
let currentRole = null;
function screen(name){
 document.body.dataset.screen=name;
 for(const id of ['access','home','detail'])$(id).hidden=id!==name;
 for(const id of ['sideOrg','deskOverview','sideModules','switchOrg'])$(id).hidden=name!=='detail';
 $('logout').hidden=name==='access';
}
async function api(path,method='GET',data){
 const token=document.cookie.split('; ').find(x=>x.startsWith('csrftoken='))?.split('=')[1] || '';
 const multipart=data instanceof FormData;
 const response=await fetch('/api/'+path,{method,headers:multipart?{'X-CSRFToken':token}:{'Content-Type':'application/json','X-CSRFToken':token},body:multipart?data:data?JSON.stringify(data):undefined});
 let result;try{result=await response.json();}catch{result={};}
 if(!response.ok){if(response.status===401)screen('access');throw new Error(result.error || (response.status===404?'Organizzazione non disponibile.':'Operazione non riuscita.'));}return result;
}
async function home(){const me=await api('session/');const data=await api('organizations/');$('welcome').textContent='Accesso come '+me.username;$('entities').replaceChildren();for(const org of data.organizations){const button=document.createElement('button');button.className='entity';const title=document.createElement('strong');title.textContent=org.name;const role=document.createElement('small');role.textContent=roles[org.role];button.append(title,role);button.onclick=()=>run(()=>detail(org.id));$('entities').append(button);}$('createForm').closest('details').open=!data.organizations.length;if(!data.organizations.length){const p=document.createElement('p');p.textContent='Non hai ancora organizzazioni. Crea il primo spazio qui sotto.';$('entities').append(p);}screen('home');}
const roles={owner:'Responsabile',editor:'Operatore',viewer:'Lettore'};
const euroAmount = new Intl.NumberFormat('it-IT', {style:'currency',currency:'EUR'});
async function configureFinance(id, org) {
 const base = '/organizations/'+id+'/';
 $('activateFinance').href=base+'fatture/';
 $('activateFinance').hidden=org.finance || org.role!=='owner';
 $('newInvoice').href=base+'fatture/?nuova=vendita#formPanel';
 $('newInvoice').hidden=!org.finance || org.role==='viewer';
 $('financeDesk').hidden=!org.finance;
 for(const link of document.querySelectorAll('#sideModules [data-path]')) {
  link.href=link.dataset.path.replace('{org}',id);
  link.hidden=link.hasAttribute('data-owner-only') && org.role!=='owner';
 }
 const notices=$('dailyNotices');
 notices.hidden=true;
 await api('organizations/'+id+'/notifiche/').then(result=>{
  if(selected!==id)return;
  const list=notices.querySelector('ul');list.replaceChildren();
  for(const item of result.items){
   const row=document.createElement('li');const link=document.createElement('a');
   link.href=item.url;link.textContent=item.title;
   row.append(link,document.createTextNode(' · '+item.due.split('-').reverse().join('/')));list.append(row);
  }
  notices.hidden=!result.items.length;
 }).catch(()=>{});
 if(!org.finance)return;
 for(const key of ['receivable','payable','overdue']) $(key).textContent='—';
 $('dueRows').textContent='Lettura dello scadenzario…';
 return api('organizations/'+id+'/scrivania/').then(data=>{
  if(selected!==id)return;
  $('receivable').textContent=euroAmount.format(data.receivable);
  $('payable').textContent=euroAmount.format(data.payable);
  $('overdue').textContent=data.overdue;
  $('dueRows').replaceChildren();
  for(const row of data.first){
   const link=document.createElement('a');link.className='due-row';link.href=base+'fatture/?documento='+row.id_tes;
   const date=document.createElement('time');date.dateTime=row.expiry;date.textContent=row.expiry.split('-').reverse().join('/');
   const partner=document.createElement('span');partner.textContent=row.partner;
   const amount=document.createElement('strong');amount.textContent=(row.tipdoc==='FAI'?'+':'−')+' '+euroAmount.format(row.residual);
   link.append(date,partner,amount);$('dueRows').append(link);
  }
  if(!data.first.length)$('dueRows').textContent='Nessuna rata aperta.';
 }).catch(()=>{if(selected===id)$('dueRows').textContent='Scadenzario temporaneamente non disponibile.';});
}
async function detail(id, view='overview'){
 const org=await api('organizations/'+id+'/');
 selected=id;
 selectedDocument=null;
 selectedCase=null;
 currentRole=org.role;
 canUpload=org.role!=='viewer';
 for (const panel of ['caseForm','casePanel','versionsPanel']) $(panel).hidden=true;
 for (const control of ['uploadBox','uploadForm','newCase']) $(control).hidden=!canUpload;
 $('search').value='';
 $('uploadForm').reset();
 $('versionForm').reset();
 $('orgName').textContent=org.name;
 $('orgRole').textContent=roles[org.role];
 $('newName').value=org.name;
 $('renameForm').hidden=org.role!=='owner';
 const sidebarOrg=$('sideOrg');
 sidebarOrg.title=org.name;
 sidebarOrg.querySelector('i').textContent=org.name.slice(0,2).toUpperCase();
 sidebarOrg.querySelector('span').textContent=org.name;
 for (const area of ['documents','cases','nextTasks']) $(area).replaceChildren();
 for (const counter of ['draftCount','reviewCount','approvedCount']) $(counter).textContent='—';
 const finance=configureFinance(id,org);
 screen('detail');
 navigate(view);

 const results=await Promise.allSettled([loadDocuments(),loadCases(),finance]);
 if (selected!==id || document.body.dataset.screen!=='detail') return;
 if (results[0].status==='rejected') $('documents').textContent='Archivio temporaneamente non disponibile.';
 if (results[1].status==='rejected') {
  $('cases').textContent='Fascicoli temporaneamente non disponibili.';
  $('nextTasks').textContent=$('cases').textContent;
 }
 if (results[2].status==='rejected') $('dueRows').textContent='Scadenzario temporaneamente non disponibile.';
}
const caseStates={draft:'In preparazione',review:'Da verificare',approved:'Verificata internamente'};
function casePath(){return 'organizations/'+selected+'/cases/';}
async function loadCases(){const org=selected;const result=await api(casePath());if(org!==selected)return;$('cases').replaceChildren();for(const item of result.cases){const button=document.createElement('button');button.className='secondary';button.style.display='block';button.textContent=item.title+' · '+caseStates[item.status];button.onclick=()=>run(()=>showCase(item.id));$('cases').append(button);}if(!result.cases.length)$('cases').textContent='Nessuna pratica creata.';}
async function caseAction(data){const panel=$('casePanel');panel.inert=true;panel.setAttribute('aria-busy','true');try{await api(casePath()+selectedCase+'/','POST',data);await showCase(selectedCase);await loadCases();}finally{panel.inert=false;panel.removeAttribute('aria-busy');}}
async function showCase(id){const org=selected;const item=await api(casePath()+id+'/');const docs=await api(documentPath());const versions=[];for(const doc of docs.documents){const d=await api(documentPath()+doc.id+'/');for(const v of d.versions)versions.push({id:v.id,label:doc.title+' / '+v.filename+' / '+new Date(v.created_at).toLocaleString('it-IT')});}if(org!==selected)return;selectedCase=id;$('caseHeading').textContent=item.title;$('caseStatus').textContent=caseStates[item.status];$('caseItems').replaceChildren();const editable=canUpload&&item.status!=='approved';for(const entry of item.items){const row=document.createElement('div');row.className='panel';const title=document.createElement('strong');title.textContent=entry.label;const select=document.createElement('select');select.setAttribute('aria-label','Versione per '+entry.label);select.style.cssText='display:block;max-width:100%;padding:10px;margin-top:12px';const empty=document.createElement('option');empty.value='';empty.textContent='Seleziona una versione';select.append(empty);for(const v of versions){const option=document.createElement('option');option.value=v.id;option.textContent=v.label;select.append(option);}if(entry.version_id&&!versions.some(v=>v.id===entry.version_id)){const option=document.createElement('option');option.value=entry.version_id;option.textContent='Versione collegata '+entry.version_id;select.append(option);}select.value=entry.version_id||'';select.disabled=!editable;const label=document.createElement('label');const checked=document.createElement('input');checked.type='checkbox';checked.style.width='auto';checked.checked=entry.checked;checked.disabled=!editable;label.append(checked,document.createTextNode(' Ho verificato questo documento'));select.onchange=()=>{checked.checked=false;};row.append(title,select,label);if(editable){const save=document.createElement('button');save.textContent='Salva collegamento e verifica';save.onclick=()=>run(()=>caseAction({action:'update_item',item_id:entry.id,version_id:select.value,checked:checked.checked}));row.append(save);}$('caseItems').append(row);}$('itemForm').hidden=!editable;$('caseActions').replaceChildren();for(const [action,text] of [['review','Invia alla revisione'],['approve','Conferma verifica interna'],['reopen','Riapri pratica']]){if(!canUpload||(action==='approve'&&(currentRole!=='owner'||item.status!=='review'))||(action==='reopen'&&(currentRole!=='owner'||item.status!=='approved'))||(action==='review'&&item.status!=='draft'))continue;const button=document.createElement('button');button.textContent=text;button.onclick=()=>run(()=>caseAction({action}));$('caseActions').append(button);}$('casePanel').hidden=false;}
$('caseForm').onsubmit=e=>{e.preventDefault();run(async()=>{const result=await api(casePath(),'POST',{title:$('caseTitle').value});$('caseForm').reset();await loadCases();await showCase(result.id);},e.currentTarget);};
$('itemForm').onsubmit=e=>{e.preventDefault();run(async()=>{await caseAction({action:'add_item',label:$('itemLabel').value});$('itemForm').reset();},e.currentTarget);};
function documentPath(){return 'organizations/'+selected+'/documents/';}
async function loadDocuments(){const org=selected;const result=await api(documentPath()+'?q='+encodeURIComponent($('search').value));if(org!==selected)return;$('documents').replaceChildren();for(const doc of result.documents){const button=document.createElement('button');button.className='secondary';button.textContent=doc.title;button.style.display='block';button.onclick=()=>run(()=>loadVersions(doc.id));$('documents').append(button);}if(!result.documents.length)$('documents').textContent='Nessun documento trovato.';}
async function loadVersions(id){const org=selected;const data=await api(documentPath()+id+'/');if(org!==selected)return;selectedDocument=id;$('documentTitle').textContent=data.title;$('versions').replaceChildren();for(const version of data.versions){const row=document.createElement('p');const link=document.createElement('a');link.href='/api/'+documentPath()+id+'/versions/'+version.id+'/download/';link.textContent=version.filename;row.append(link,document.createTextNode(' · '+new Date(version.created_at).toLocaleString('it-IT')+' · '+version.size+' byte'));const hash=document.createElement('small');hash.style.display='block';hash.style.overflowWrap='anywhere';hash.textContent='SHA-256: '+version.sha256;row.append(hash);if(version.pdf){const reading=document.createElement('a');reading.href='/organizations/'+org+'/lettura-pdf/'+version.id+'/';reading.textContent='Apri lettura OCR e dati';row.append(reading,document.createTextNode(' '));}if(canUpload){const review=document.createElement('a');review.href='/organizations/'+org+'/agenti/?documento='+id+'&versione='+version.id;review.textContent='Analizza versione con IA';row.append(review);}$('versions').append(row);}$('versionForm').hidden=!canUpload;$('versionsPanel').hidden=false;}
$('searchForm').onsubmit=e=>{e.preventDefault();run(loadDocuments,e.currentTarget);};
$('uploadForm').onsubmit=e=>{e.preventDefault();run(async()=>{const data=new FormData();data.append('title',$('docTitle').value);data.append('file',$('docFile').files[0]);const result=await api(documentPath(),'POST',data);$('uploadForm').reset();$('search').value='';await loadDocuments();await loadVersions(result.document_id);$('notice').textContent='Documento salvato.';},e.currentTarget);};
$('versionForm').onsubmit=e=>{e.preventDefault();run(async()=>{const data=new FormData();data.append('file',$('versionFile').files[0]);const id=selectedDocument;await api(documentPath()+id+'/','POST',data);$('versionForm').reset();await loadVersions(id);$('notice').textContent='Nuova versione salvata. Gli originali sono conservati.';},e.currentTarget);};
async function run(task,form){
 const notice=$('notice');
 const pending=form?.dataset.waitLabel;
 notice.textContent=pending||'';
 if(pending)notice.classList.add('work-status','is-active');
 const button=form?.querySelector('button');
 if(button)button.disabled=true;
 try{await task();}
 catch(error){notice.textContent=error.message;}
 finally{
  if(pending)notice.classList.remove('is-active');
  if(button)button.disabled=false;
 }
}
$('createForm').onsubmit=e=>{e.preventDefault();run(async()=>{const org=await api('organizations/','POST',{name:$('name').value});$('name').value='';await detail(org.id);},e.currentTarget);};
$('renameForm').onsubmit=e=>{e.preventDefault();run(async()=>{await api('organizations/'+selected+'/','PATCH',{name:$('newName').value});await detail(selected);$('notice').textContent='Nome aggiornato.';},e.currentTarget);};
$('logout').onclick=()=>run(async()=>{await api('logout/','POST');selected=null;$('entities').replaceChildren();$('orgName').textContent='';$('newName').value='';history.replaceState(null,'','/');screen('access');});


function navigate(view){
 if(!selected){run(home);return;}
 for(const name of ['overview','archive','practices'])$(name+'View').hidden=name!==view;
 for(const button of document.querySelectorAll('[data-view]')) {
  const current=button.dataset.view===view;
  button.classList.toggle('active',current);
  if(current) {
   button.setAttribute('aria-current','page');
   const group=button.closest('details');
   if(group) group.open=true;
  } else {
   button.removeAttribute('aria-current');
  }
 }
 const query=new URLSearchParams({ente:selected});
 if(view!=='overview')query.set('vista',view);
 history.replaceState(null,'','/?'+query);
 window.scrollTo(0,0);
}
document.querySelectorAll('[data-view]').forEach(button=>button.onclick=()=>navigate(button.dataset.view));
$('switchOrg').onclick=()=>run(home);
$('openArchive').onclick=()=>navigate('archive');
$('newCase').onclick=()=>{navigate('practices');$('caseForm').hidden=false;$('caseTitle').focus();};
const originalHome=home;
home=async function(){await originalHome();selected=null;history.replaceState(null,'','/');};

async function openWorkspace(){
 const query=new URLSearchParams(location.search);
 const org=query.get('ente');
 const view=query.get('vista');
 if(org && /^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i.test(org)){
  try{
   await detail(org,view==='archive' || view==='practices' ? view : 'overview');
   const caseId=query.get('fascicolo');
   if(view==='practices' && caseId && /^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i.test(caseId)){
    await run(async()=>{
     await showCase(caseId);
     if(selected===org && selectedCase===caseId){
      history.replaceState(null,'','/?'+new URLSearchParams({ente:org,vista:view,fascicolo:caseId}));
      $('casePanel').scrollIntoView();
     }
    });
   }
   return;
  }catch(error){
   await home();
   $('notice').textContent=error.message;
   return;
  }
 }
 await home();
}
loadCases=async function(){
 const org=selected;const result=await api(casePath());if(org!==selected)return;
 for(const state of ['draft','review','approved'])$(state+'Count').textContent=result.cases.filter(c=>c.status===state).length;
 $('cases').replaceChildren();$('nextTasks').replaceChildren();
 for(const item of result.cases){
  const done=item.items.filter(i=>i.checked&&i.version_id).length;
  const card=document.createElement('button');card.className='case-card';
  const status=document.createElement('span');status.className='pill';status.textContent=caseStates[item.status];
  const title=document.createElement('h3');title.textContent=item.title;
  const progress=document.createElement('div');progress.className='progress';const bar=document.createElement('i');bar.style.width=(item.items.length?done/item.items.length*100:0)+'%';progress.append(bar);
  const count=document.createElement('p');count.textContent=done+' di '+item.items.length+' documenti verificati';
  card.append(status,title,progress,count);card.onclick=()=>run(()=>showCase(item.id));$('cases').append(card);
  if(item.status!=='approved'){
   const task=document.createElement('button');task.className='task';task.textContent=item.title+' →';const hint=document.createElement('small');hint.textContent=item.status==='review'?'Il fascicolo attende la verifica del responsabile.':!item.items.length?'Definisci i documenti da raccogliere.':(item.items.length-done)+' documenti da collegare o verificare.';task.append(hint);task.onclick=()=>run(()=>showCase(item.id));$('nextTasks').append(task);
  }
 }
 if(!result.cases.length){$('cases').textContent='Nessun fascicolo. Usa «Nuovo fascicolo» per iniziare.';}
 if(!$('nextTasks').children.length){const empty=document.createElement('p');empty.className='empty';empty.textContent=result.cases.length?'Tutti i fascicoli visualizzati sono verificati. Aprine uno per esportarlo.':'Il tuo spazio è pronto. Crea il primo fascicolo e definisci i documenti necessari.';$('nextTasks').append(empty);}
};
const originalShowCase=showCase;
showCase=async function(id){
 await originalShowCase(id);const ai=document.createElement('a');ai.href='/organizations/'+selected+'/agenti/?fascicolo='+id;ai.textContent='Analizza fascicolo con IA';ai.className='secondary';$('caseActions').append(ai);navigate('practices');$('caseForm').hidden=true;
 const data=await api(casePath()+id+'/');
 const requirements=Array.from($('caseItems').children);
 for(const [index,item] of data.items.entries()){
  if(!item.pdf || !requirements[index])continue;
  const reading=document.createElement('a');
  reading.href='/organizations/'+selected+'/lettura-pdf/'+item.version_id+'/';
  reading.textContent='Apri lettura PDF';
  requirements[index].append(reading);
 }
 const step={draft:0,review:1,approved:2}[data.status];
 document.querySelectorAll('.workflow span').forEach((el,i)=>el.classList.toggle('active',i<=step));
 $('caseHistory').replaceChildren();
 const labels={'case.created':'Fascicolo creato','case.add_item':'Voce aggiunta','case.update_item':'Documento collegato o verificato','case.review':'Inviato alla revisione','case.approve':'Verifica interna confermata','case.reopen':'Fascicolo riaperto','case.remove_item':'Voce rimossa','case.rename':'Titolo modificato','case.exported':'Fascicolo esportato'};
 for(const event of data.history){const row=document.createElement('div');row.className='history-row';row.textContent=(labels[event.action]||event.action)+' · '+event.actor+' · '+new Date(event.at).toLocaleString('it-IT');$('caseHistory').append(row);}
 if(canUpload&&data.status!=='approved'){
  const rename=document.createElement('form');rename.className='inline-form';
  const label=document.createElement('label');label.textContent='Titolo del fascicolo';label.htmlFor='renameCaseTitle';
  const input=document.createElement('input');input.id='renameCaseTitle';input.value=data.title;input.maxLength=200;input.required=true;
  const save=document.createElement('button');save.textContent='Aggiorna titolo';save.className='secondary';rename.append(label,input,save);
  rename.onsubmit=e=>{e.preventDefault();run(()=>caseAction({action:'rename',title:input.value}),rename);};
  $('caseActions').append(rename);
  Array.from($('caseItems').children).forEach((row,index)=>{const remove=document.createElement('button');remove.className='secondary';remove.textContent='Rimuovi voce';remove.onclick=()=>{if(confirm('Rimuovere questa voce dalla checklist? Il documento rimane in archivio.'))run(()=>caseAction({action:'remove_item',item_id:data.items[index].id}));};row.append(remove);});
 }
 if(data.status==='approved'){
  const exportForm=document.createElement('form');
  exportForm.method='post';
  exportForm.action='/api/'+casePath()+id+'/export/';
  const token=document.createElement('input');
  token.type='hidden';token.name='csrfmiddlewaretoken';
  token.value=document.cookie.split('; ').find(value=>value.startsWith('csrftoken='))?.slice(10)||'';
  const button=document.createElement('button');
  button.id='exportCase';button.textContent='Scarica fascicolo ZIP';
  exportForm.append(token,button);$('caseActions').append(exportForm);
 }
};
if (document.body.dataset.screen!=='access') {
 openWorkspace().catch(error=>{if(error.message!=='Accesso richiesto.')$('notice').textContent=error.message;});
}
