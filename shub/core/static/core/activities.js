'use strict';
const $=id=>document.getElementById(id), main=document.querySelector('main'), owner=main.dataset.owner==='1';
const money=n=>Number(n).toLocaleString('it-IT',{style:'currency',currency:'EUR'}), el=(tag,text)=>{const n=document.createElement(tag);if(text!==undefined)n.textContent=text;return n;};
const today=()=>{const d=new Date();return [d.getFullYear(),String(d.getMonth()+1).padStart(2,'0'),String(d.getDate()).padStart(2,'0')].join('-');};
let busy=false,last='',key='';
function button(text,fn){const b=el('button',text);b.type='button';b.onclick=fn;return b;}
function table(id,heads,records,empty){const box=$(id);box.replaceChildren();if(!records.length){box.append(el('p',empty));return;}const t=el('table');const row=t.createTHead().insertRow();heads.forEach(h=>row.append(el('th',h)));const body=t.createTBody();for(const rec of records){const r=body.insertRow();for(const v of rec){const c=r.insertCell();if(v instanceof Node)c.append(v);else c.textContent=v??'';}}box.append(t);}
function select(node,options){node.replaceChildren();for(const [v,t] of options){const o=el('option',t);o.value=v;node.append(o);}}
async function call(payload){const options={cache:'no-store'};let path=main.dataset.api;if(payload){const st=JSON.stringify(payload);if(st!==last){last=st;key=crypto.randomUUID();}options.method='POST';options.headers={'Content-Type':'application/json','X-CSRFToken':document.cookie.split('; ').find(x=>x.startsWith('csrftoken='))?.slice(10)||''};options.body=JSON.stringify({...payload,key});}else path+='?activities='+encodeURIComponent($('year').value);
 const res=await fetch(path,options);const data=await res.json();if(!res.ok)throw Error(data.error||'Operazione non riuscita.');if(payload){last='';key='';}return data;}
async function run(fn){if(busy)return;busy=true;$('notice').textContent='';try{await fn();}catch(e){$('notice').textContent=e.message;}finally{busy=false;}}
async function mutate(p,text){const result=await call(p);await load();$('notice').textContent=typeof text==='function'?text(result):text;}
const edit=main.dataset.write==='1';let selectedCourse,selectedBooking;
async function load(){
 const data=await call();
 for(const id of ['reserve','bill','cancelForm','refundForm'])if($(id))$(id).hidden=true;
 table('courses',['Attività','Inizio','Posti liberi','Tariffa',''],data.courses.map(c=>[c.title,c.starts,c.capacity-c.used,Number(c.price)?money(c.price)+' + IVA '+Number(c.aliquo)+'%':'Gratuita',edit&&c.capacity>c.used?button('Iscrivi partecipante',()=>{selectedCourse=c.id;$('reserve').hidden=false;$('book').reset();const f=$('book');if(main.dataset.crmReference){f.elements.participant.value=main.dataset.crmName;f.elements.reference.value=main.dataset.crmReference;}$('heading').textContent='Iscrizione · '+c.title;$('payerLabel').hidden=Number(c.price)===0;$('book').elements.payer.required=Number(c.price)>0;$('reserve').scrollIntoView();}):'']),'Nessuna attività per l’anno selezionato.');
 if(edit)select($('book').elements.payer,[['','Seleziona il cliente'],...data.payers.map(p=>[p.codice,p.name])]);
 if(owner){const f=$('create');for(const [key,items] of [['account',data.accounts],['vat',data.vat],['term',data.terms]])select(f.elements[key],[['','Seleziona'],...items.map(i=>[i.codice,i.codice+' · '+i.descri])]);}
 if(owner)select($('refundForm').elements.treasury,[['','Seleziona'],...data.treasury.map(a=>[a.codice,a.descri])]);
 table('bookings',['Partecipante','Attività','Stato','Fattura / residuo','Azioni'],data.bookings.map(b=>{
 const actions=el('div');let link='—';
 if(b.invoice){link=el('a','Fattura '+b.numfat+' · residuo '+money(b.residual));link.href='../fatture/?documento='+b.invoice;}
 if(edit&&b.active){
 if(Number(b.price)>0&&!b.invoice)actions.append(button('Prepara fattura',()=>{selectedBooking=b.id;$('cancelForm').hidden=true;$('bill').hidden=false;$('billTitle').textContent='Fattura · '+b.participant+' · '+b.title;$('bill').elements.date.value=today();$('bill').scrollIntoView();}));
 if(!Number(b.collected))actions.append(button('Annulla iscrizione',()=>{selectedBooking=b.id;$('bill').hidden=true;if($('refundForm'))$('refundForm').hidden=true;$('cancelForm').hidden=false;$('cancelTitle').textContent=b.invoice?'Annullamento con verifica della fattura: se interamente aperta sarà emessa una nota di credito integrale.':'Annullamento · '+b.participant;$('cancelForm').elements.reason.value='';$('cancelForm').scrollIntoView();}));
 if(owner&&Number(b.collected))actions.append(button('Annulla e registra rimborso',()=>{
  selectedBooking=b.id;$('bill').hidden=true;$('cancelForm').hidden=true;
  const form=$('refundForm');form.reset();form.hidden=false;form.elements.amount.value=b.collected;
  form.elements.date.value=today();$('refundTitle').textContent='Rimborso · '+b.participant+' · '+money(b.collected);form.scrollIntoView();
 }));}
 if(b.refund_credit){const credit=el('a','Nota di credito · rimborso '+money(b.refunded));credit.href='../fatture/?documento='+b.refund_credit;actions.append(credit,el('small','Prima nota '+b.refund_entry+' · '+b.refund_reference));}
 return [b.participant,b.title,b.active?'Iscrizione confermata':'Annullata · '+b.cancel_reason,link,actions];}),'Nessuna prenotazione.');
}
if(owner){const f=$('create');const mode=()=>{$('tariff').hidden=$('tariff').disabled=f.elements.mode.value==='free';};f.elements.mode.onchange=mode;
 f.onsubmit=e=>{e.preventDefault();const data=Object.fromEntries(new FormData(f));run(async()=>{await call({action:'activity_create',...data});$('year').value=data.starts.slice(0,4);f.reset();mode();await load();$('notice').textContent='Attività creata.';});};}
if(edit){$('book').onsubmit=e=>{e.preventDefault();const data=Object.fromEntries(new FormData(e.currentTarget));run(()=>mutate({action:'activity_book',activity:selectedCourse,...data},'Iscrizione confermata.'));};
 $('bill').onsubmit=e=>{e.preventDefault();run(()=>mutate({action:'activity_bill',booking:selectedBooking,date:$('bill').elements.date.value},'Fattura contabilizzata e scadenze disponibili.'));};
 $('cancelForm').onsubmit=e=>{e.preventDefault();run(()=>mutate({action:'activity_cancel',booking:selectedBooking,reason:$('cancelForm').elements.reason.value,date:today()},r=>r.credit?'Iscrizione annullata con nota di credito.':'Iscrizione annullata.'));};}
if(owner)$('refundForm').onsubmit=e=>{e.preventDefault();const form=e.currentTarget;const data=Object.fromEntries(new FormData(form));run(()=>mutate({action:'activity_refund',booking:selectedBooking,...data,confirmed:form.elements.confirmed.checked},'Nota di credito e rimborso registrati.'));};
$('year').value=today().slice(0,4);$('year').onchange=()=>run(load);run(load);
