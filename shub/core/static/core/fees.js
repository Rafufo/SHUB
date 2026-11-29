'use strict';
const $=id=>document.getElementById(id), main=document.querySelector('main'), owner=main.dataset.owner==='1',edit=main.dataset.write==='1';
const money=n=>Number(n).toLocaleString('it-IT',{style:'currency',currency:'EUR'}), el=(tag,text)=>{const n=document.createElement(tag);if(text!==undefined)n.textContent=text;return n;};
const today=()=>{const d=new Date();return [d.getFullYear(),String(d.getMonth()+1).padStart(2,'0'),String(d.getDate()).padStart(2,'0')].join('-');};
let busy=false,fee=null,last='',key='';
function button(text,fn){const b=el('button',text);b.type='button';b.onclick=fn;return b;}
function table(id,heads,records,empty){const box=$(id);box.replaceChildren();if(!records.length){box.append(el('p',empty));return;}const t=el('table');const row=t.createTHead().insertRow();heads.forEach(h=>row.append(el('th',h)));const body=t.createTBody();for(const rec of records){const r=body.insertRow();for(const v of rec){const c=r.insertCell();if(v instanceof Node)c.append(v);else c.textContent=v??'';}}box.append(t);}
function select(node,options){node.replaceChildren();for(const [v,t] of options){const o=el('option',t);o.value=v;node.append(o);}}
async function call(payload){const options={cache:'no-store'};let path=main.dataset.api;if(payload){const st=JSON.stringify(payload);if(st!==last){last=st;key=crypto.randomUUID();}options.method='POST';options.headers={'Content-Type':'application/json','X-CSRFToken':document.cookie.split('; ').find(x=>x.startsWith('csrftoken='))?.slice(10)||''};options.body=JSON.stringify({...payload,key});}else path+='?fees='+encodeURIComponent($('year').value);
 const res=await fetch(path,options);const data=await res.json();if(!res.ok)throw Error(data.error||'Operazione non riuscita.');if(payload){last='';key='';}return data;}
async function run(fn){if(busy)return;busy=true;$('notice').textContent='';try{await fn();}catch(e){$('notice').textContent=e.message;}finally{busy=false;}}
async function mutate(p,text){const result=await call(p);await load();$('notice').textContent=typeof text==='function'?text(result):text;}
async function load(){
 const d=await call();fee=null;$('payment').hidden=true;
 const owed=d.positions.reduce((s,p)=>s+Math.round(Number(p.amount)*100),0),open=d.positions.reduce((s,p)=>s+Math.round(Number(p.residual)*100),0);
 $('expected').textContent=money(owed/100);$('open').textContent=money(open/100);$('collected').textContent=money((owed-open)/100);
 table('positions',['Socio','Categoria','Scadenza','Dovuto','Residuo',''],d.positions.map(p=>[p.name,p.category,p.due,money(p.amount),money(p.residual),Number(p.residual)===0?'Saldata':edit?button('Incassa',()=>{fee=p.id;const f=$('payment');f.hidden=false;$('payTitle').textContent='Incasso · '+p.name;f.elements.amount.value=p.residual;f.elements.amount.max=p.residual;f.elements.date.value=today();f.scrollIntoView();}):'Aperta']),'Nessuna quota assegnata per questa annualità.');
 table('plans',['Categoria','Quota','Delibera','Scadenza','Conto',''],d.plans.map(p=>[p.category,money(p.amount),p.decision_ref,p.due,p.revenue,owner?button('Assegna ai soci',()=>{if(confirm('Assegnare la quota '+p.yr+' ai soci ammessi della categoria '+p.category+'? Le quote già presenti restano invariate.'))run(()=>mutate({action:'fee_assign',plan:p.id},r=>'Quote assegnate: '+r.assigned+'.'));}):'']),'Nessuna tariffa deliberata.');
 table('members',['N.','Socio','Categoria','Ammissione'],d.members.map(m=>[m.id,m.name,m.category,m.admitted]),'Nessun socio registrato.');
 table('receipts',['N.','Socio','Data','Importo','Stato',''],d.receipts.map(r=>{const a=el('a','Ricevuta '+r.id);a.href='ricevute/'+r.id+'/';return [a,r.name,r.paid,money(r.amount),r.reversal?'Stornata':'Registrata',owner&&!r.reversal?button('Storna',()=>{if(confirm('Stornare oggi la ricevuta '+r.id+'? Il residuo verrà riaperto.'))run(()=>mutate({action:'fee_reverse',receipt:r.id,date:today()},'Incasso stornato.'));}):''];}),'Ancora nessuna ricevuta.');
 if(owner)select($('plan').elements.account,[['','Scegli il conto o un mastro'],...d.accounts.map(a=>[a.codice,(a.codice%1000000===0?'Crea/conferma sottoconto in: ':'')+a.codice+' · '+a.descri])]);
 select($('payment').elements.treasury,d.treasury.map(t=>[t.codice,t.descri]));
}
for(const [id,action,title] of [['member','fee_member','Socio registrato.'],['plan','fee_plan','Tariffa salvata.'],['payment','fee_collect','Incasso registrato.']]){const f=$(id);if(f)f.onsubmit=e=>{e.preventDefault();run(async()=>{await mutate({action,...Object.fromEntries(new FormData(f)),year:$('year').value,fee},title);f.reset();});};}
const agendaYear=new URLSearchParams(location.search).get('year');
$('year').value=/^20\d{2}$/.test(agendaYear||'')?agendaYear:today().slice(0,4);$('year').onchange=()=>run(load);run(load);
