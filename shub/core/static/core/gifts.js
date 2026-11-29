'use strict';
const $=id=>document.getElementById(id), main=document.querySelector('main'), owner=main.dataset.owner==='1';
const money=n=>Number(n).toLocaleString('it-IT',{style:'currency',currency:'EUR'}), el=(tag,text)=>{const n=document.createElement(tag);if(text!==undefined)n.textContent=text;return n;};
const today=()=>{const d=new Date();return [d.getFullYear(),String(d.getMonth()+1).padStart(2,'0'),String(d.getDate()).padStart(2,'0')].join('-');};
let busy=false,last='',key='';
function button(text,fn){const b=el('button',text);b.type='button';b.onclick=fn;return b;}
function table(id,heads,records,empty){const box=$(id);box.replaceChildren();if(!records.length){box.append(el('p',empty));return;}const t=el('table');const row=t.createTHead().insertRow();heads.forEach(h=>row.append(el('th',h)));const body=t.createTBody();for(const rec of records){const r=body.insertRow();for(const v of rec){const c=r.insertCell();if(v instanceof Node)c.append(v);else c.textContent=v??'';}}box.append(t);}
function select(node,options){node.replaceChildren();for(const [v,t] of options){const o=el('option',t);o.value=v;node.append(o);}}
async function call(payload){const options={cache:'no-store'};let path=main.dataset.api;if(payload){const st=JSON.stringify(payload);if(st!==last){last=st;key=crypto.randomUUID();}options.method='POST';options.headers={'Content-Type':'application/json','X-CSRFToken':document.cookie.split('; ').find(x=>x.startsWith('csrftoken='))?.slice(10)||''};options.body=JSON.stringify({...payload,key});}else path+='?gifts='+encodeURIComponent($('year').value);
 const res=await fetch(path,options);const data=await res.json();if(!res.ok)throw Error(data.error||'Operazione non riuscita.');if(payload){last='';key='';}return data;}
async function run(fn){if(busy)return;busy=true;$('notice').textContent='';try{await fn();}catch(e){$('notice').textContent=e.message;}finally{busy=false;}}
async function mutate(p,text){const result=await call(p);await load();$('notice').textContent=typeof text==='function'?text(result):text;}
let reversal=null;
async function load(){
 const d=await call(),y=$('year').value;
 let incoming=0,out=0;const totals=new Map();
 for(const g of d.gifts){const n=Math.round(Number(g.amount)*100),i=g.paid.slice(0,4)===y?n:0,r=g.reversed_on?.slice(0,4)===y?n:0;incoming+=i;out+=r;totals.set(g.purpose_id,(totals.get(g.purpose_id)||0)+i-r);}
 $('gross').textContent=money(incoming/100);$('reversed').textContent=money(out/100);$('net').textContent=money((incoming-out)/100);
 table('purposes',['Destinazione','Utilizzo','Conto','Movimento netto anno'],d.purposes.map(p=>[p.label,Number(p.restricted)?'Vincolato':'Libero',p.account,money((totals.get(p.id)||0)/100)]),'Nessuna destinazione configurata.');
 if($('purpose'))select($('purpose').elements.account,[['','Scegli un sottoconto o mastro'],...d.accounts.map(a=>[a.codice,(a.codice%1000000===0?'Crea o riusa sottoconto nel mastro: ':'')+a.codice+' · '+a.descri])]);
 if($('collect')){select($('collect').elements.purpose,[['','Scegli la destinazione'],...d.purposes.map(p=>[p.id,p.label+(Number(p.restricted)?' · vincolata':' · libera')])]);select($('collect').elements.treasury,d.treasury.map(t=>[t.codice,t.descri]));}
 if($('reverse'))$('reverse').hidden=true;
 table('gifts',['Ricevuta','Incasso','Donatore','Destinazione','Importo','Stato',''],d.gifts.map(g=>{const a=el('a','D-'+g.id);a.href='ricevute/'+g.id+'/';return [a,g.paid,g.donor||'Anonimo',g.label,money(g.amount),g.reversal?'Stornata il '+g.reversed_on:'Registrata',owner&&!g.reversal?button('Storna',()=>{reversal=g.id;$('reverse').hidden=false;$('reverseTitle').textContent='Storno ricevuta D-'+g.id;$('reverse').elements.date.value=today();$('reverse').elements.date.min=g.paid;$('reverse').scrollIntoView();}):''];}),'Nessun incasso o storno nell’anno selezionato.');
}
if($('purpose'))$('purpose').onsubmit=e=>{e.preventDefault();const f=e.currentTarget,v=Object.fromEntries(new FormData(f));run(async()=>{await mutate({...v,action:'gift_purpose',restricted:v.restricted==='1'},'Destinazione configurata.');f.reset();});};
if($('collect')){
 const f=$('collect');f.elements.date.value=today();
 $('anon').onchange=()=>{const anon=$('anon').checked;$('identity').hidden=anon;f.elements.donor.required=!anon;f.elements.donor.disabled=anon;f.elements.tax.disabled=anon;};
 f.onsubmit=e=>{e.preventDefault();const v=Object.fromEntries(new FormData(f));run(async()=>{const result=await call({...v,action:'gift_collect',anonymous:$('anon').checked});$('year').value=v.date.slice(0,4);f.reset();$('anon').onchange();await load();f.elements.date.value=today();$('notice').textContent='Incasso registrato. Ricevuta D-'+result.receipt+' · prima nota '+result.entry+'.';});};
}
if($('reverse'))$('reverse').onsubmit=e=>{e.preventDefault();const v=Object.fromEntries(new FormData(e.currentTarget));run(()=>mutate({...v,action:'gift_reverse',receipt:reversal},'Storno registrato.'));};
$('year').value=today().slice(0,4);$('year').onchange=()=>run(load);run(load);
