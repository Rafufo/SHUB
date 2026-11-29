'use strict';
const by=id=>document.getElementById(id), main=document.querySelector('main'), canWrite=main.dataset.write==='1';
const kinds={FAI:'Fattura di vendita',AFA:'Fattura di acquisto',FNC:'Nota di credito a cliente',AFC:'Nota di credito da fornitore'};
let catalog,doc,side,creditSource=null,busy=false,lastBody='',lastKey='',purchaseReading=null;
let pendingPurchaseReading = null;
const today=()=>{const d=new Date();return [d.getFullYear(),String(d.getMonth()+1).padStart(2,'0'),String(d.getDate()).padStart(2,'0')].join('-');};
const eur=x=>Number(x).toLocaleString('it-IT',{style:'currency',currency:'EUR'});
function el(tag,txt){const n=document.createElement(tag);if(txt!==undefined)n.textContent=txt;return n;}
function option(value,text){const o=el('option',text);o.value=value;return o;}
function button(text,handler){const b=el('button',text);b.type='button';b.onclick=handler;return b;}
async function request(id,payload){
 const options={cache:'no-store'};
 if(payload){const body=JSON.stringify(payload);if(body!==lastBody){lastKey=crypto.randomUUID();lastBody=body;}
 options.method='POST';options.headers={'Content-Type':'application/json','X-CSRFToken':document.cookie.split('; ').find(x=>x.startsWith('csrftoken='))?.slice(10)||''};options.body=JSON.stringify({...payload,key:lastKey});}
 const res=await fetch(main.dataset.api+(id?'?id='+encodeURIComponent(id):''),options);
 let data;try{data=await res.json();}catch{throw Error('Sessione o servizio non disponibile.');}
 if(!res.ok)throw Error(data.error||'Operazione non disponibile.');
 if(payload){lastBody='';lastKey='';}return data;
}
async function run(f){if(busy)return;busy=true;by('message').textContent='';try{await f();}catch(e){by('message').textContent=e.message;}finally{busy=false;}}
function table(target,headers,records){const t=el('table');t.className='financial-table';const h=t.createTHead().insertRow();for(const text of headers)h.append(el('th',text));const body=t.createTBody();for(const record of records){const row=body.insertRow();for(const v of record){const cell=row.insertCell();if(v instanceof Node)cell.append(v);else cell.textContent=v??'';}}target.replaceChildren(t);}
let registerPage=0;
const pageSize=20;
function renderRegister(){
 if(!catalog)return;
 const dues=new Map();
 for(const part of catalog.dues){
  const id=String(part.id_tes), item=dues.get(id)||{cents:0,date:part.expiry};
  item.cents+=Math.round(Number(part.residual)*100);
  if(part.expiry<item.date)item.date=part.expiry;
  dues.set(id,item);
 }
 const query=by('docSearch').value.trim().toLocaleLowerCase('it'), side=by('docSide').value, status=by('docStatus').value;
 const records=[];
 for(const d of catalog.documents){
  const due=dues.get(String(d.id_tes)),sale=['FAI','FNC'].includes(d.tipdoc);
  const closed=!due&&Number(d.has_schedule)&&['FAI','AFA'].includes(d.tipdoc);
  if(side&&side!==(sale?'sale':'purchase'))continue;
  if(query&&!String(d.numfat+' '+(d.partner||'')).toLocaleLowerCase('it').includes(query))continue;
  if(status==='open'&&!due||status==='closed'&&!closed||status==='overdue'&&(!due||due.date>=today()))continue;
  records.push({d,due,closed});
 }
 registerPage=Math.min(registerPage,Math.max(0,Math.ceil(records.length/pageSize)-1));
 const start=registerPage*pageSize;
 table(by('list'),['Documento','Numero','Data','Controparte','Totale','Prossima scadenza','Residuo',''],records.slice(start,start+pageSize).map(({d,due,closed})=>[
  kinds[d.tipdoc],d.numfat,d.datfat,d.partner,d.total==null?'—':eur(d.total),due?.date||'—',due?eur(due.cents/100):closed?'Saldata':'—',button('Apri',()=>run(()=>show(d.id_tes)))]));
 if(!records.length)by('list').textContent='Nessun documento corrispondente.';
 by('docCount').textContent=records.length?(start+1)+'–'+Math.min(start+pageSize,records.length)+' di '+records.length+' documenti':'0 documenti';
 by('prevDocs').disabled=start===0;by('nextDocs').disabled=start+pageSize>=records.length;
}
for(const id of ['docSearch','docSide','docStatus'])by(id).addEventListener('input',()=>{registerPage=0;renderRegister();});
by('prevDocs').onclick=()=>{registerPage--;renderRegister();};
by('nextDocs').onclick=()=>{registerPage++;renderRegister();};
let selectedInstallment=null;
function prepareSettlement(amount,installment=null){
 selectedInstallment=installment;
 by('settlement').hidden=false;
 by('payDate').min=doc.datfat;
 by('payDate').value=today()<doc.datfat?doc.datfat:today();
 by('amount').value=amount;
 by('amount').max=amount;
 by('amount').focus();
}
function renderDues(){
 if(!catalog)return;
 const direction=by('dueDirection').value, until=by('dueUntil').value;
 const first=new Set(), records=[];
 let incoming=0,outgoing=0;
 for(const d of catalog.dues){
  const next=!first.has(d.id_tes);
  first.add(d.id_tes);
  if((direction&&direction!==d.tipdoc)||(until&&d.expiry>until))continue;
  const sale=d.tipdoc==='FAI', cents=Math.round(Number(d.residual)*100);
  if(sale)incoming+=cents;else outgoing+=cents;
  const actions=el('div');actions.append(button('Apri fattura',()=>run(()=>show(d.id_tes))));
  if(canWrite&&next)actions.append(button(sale?'Incassa rata':'Paga rata',()=>run(async()=>{
   await show(d.id_tes);prepareSettlement(d.residual,d.installment);
  })));
  records.push([d.expiry,sale?'Da incassare':'Da pagare',d.partner,d.numfat,eur(d.amount),eur(d.residual),actions]);
 }
 by('dueSummary').textContent='Da incassare '+eur(incoming/100)+' · Da pagare '+eur(outgoing/100);
 table(by('dueList'),['Scadenza','Flusso','Controparte','Fattura','Rata','Residuo',''],records);
 if(!records.length)by('dueList').textContent='Nessuna rata aperta per la selezione.';
}
for(const id of ['dueDirection','dueUntil'])by(id).addEventListener('input',renderDues);
let makingQuote=false, selectedQuote, quoteDecision;
function openQuote(q,order=false){
 selectedQuote=q;
 by('quoteSheet').hidden=false;
 if(canWrite)by('quoteDecision').hidden=true;
 by('quoteName').textContent=order?'Ordine n. '+q.order_number+' del '+q.order_date+' · da preventivo n. '+q.numdoc:'Preventivo n. '+q.numdoc+' del '+q.datemi;
 by('quotePartner').textContent=q.partner;
 const lines=catalog.quote_lines.filter(r=>String(r.id_tes)===String(order?q.order_id:q.quote_id));
 const taxable=new Map();
 table(by('quoteLines'),['Descrizione','Quantità',...(order?['Da fatturare']:[]),'Prezzo','IVA','Imponibile'],lines.map(r=>{
  const cents=Math.round(Math.round(Number(r.quanti)*100)*Math.round(Number(r.prelis)*100)/100);
  taxable.set(r.pervat,(taxable.get(r.pervat)||0)+cents);
  return [r.descri,Number(r.quanti),...(order?[Number(r.remaining)]:[]),eur(r.prelis),Number(r.pervat)+'%',eur(cents/100)];
 }));
 const total=[...taxable].reduce((sum,[rate,cents])=>sum+cents+Math.round(cents*Number(rate)/100),0);
 by('quoteTotal').textContent='Totale IVA inclusa '+eur(total/100);
 const actions=by('quoteActions');actions.replaceChildren(button(order?'Stampa ordine':'Stampa preventivo',()=>{
  document.body.classList.add('print-quote');
  window.addEventListener('afterprint',()=>document.body.classList.remove('print-quote'),{once:true});
  window.print();
 }));
 if(q.order_id)actions.append(button(order?'Apri preventivo originario':'Apri ordine '+q.order_number,()=>openQuote(q,!order)));
 const bills=catalog.order_invoices.filter(b=>q.order_id && String(b.order_id)===String(q.order_id));
 for(const b of bills)actions.append(button('Apri fattura '+b.numfat+' del '+b.datfat,()=>run(()=>show(b.invoice))));
 if(q.invoice&&!bills.length)actions.append(button('Apri fattura collegata',()=>run(()=>show(q.invoice))));
 if(!q.invoice&&canWrite&&!Number(q.cancelled)&&(order||!q.order_id)){
  for(const [action,label] of (order?[['order_bill','Genera fattura'],['order_cancel',bills.length?'Annulla residuo ordine':'Annulla ordine']]:[['quote_order','Conferma ordine cliente'],['quote_bill','Genera fattura'],['quote_cancel','Annulla preventivo']])){
   actions.append(button(label,()=>{
    const inputs=by('billQuantities');inputs.replaceChildren();
    if(action==='order_bill')for(const r of lines.filter(line=>Number(line.remaining)>0)){
     const label=el('label','Quantità da fatturare · '+r.descri),field=el('input');
     field.type='number';field.step='.01';field.min='0';field.max=Number(r.remaining);field.value=Number(r.remaining);
     field.dataset.line=r.id_rig;label.append(field);inputs.append(label);
    }
    quoteDecision=action;by('decisionTitle').textContent=label+' · '+(order?'ordine '+q.order_number:'preventivo '+q.numdoc);
    by('quoteDecision').hidden=false;by('billDateLabel').hidden=action.endsWith('cancel');
    by('billDate').required=!action.endsWith('cancel');by('billDate').min=order?q.order_date:q.datemi;
    by('billDate').value=by('billDate').min>today()?by('billDate').min:today();
   }));
  }
 }
}
function renderQuotes(){
 by('quoteSheet').hidden=true;if(canWrite)by('quoteDecision').hidden=true;
 table(by('quotes'),['Numero','Data','Cliente','Stato',''],catalog.quotes.map(q=>[
  q.numdoc,q.datemi,q.partner,q.invoice?'Fatturato':Number(q.cancelled)?'Annullato':catalog.order_invoices.some(b=>q.order_id&&String(b.order_id)===String(q.order_id))?'Fatturato in parte':q.order_id?'Ordine '+q.order_number:'Aperto',button(q.order_id?'Apri ordine':'Apri preventivo',()=>openQuote(q,Boolean(q.order_id)))]));
 if(!catalog.quotes.length)by('quotes').textContent='Nessun preventivo registrato.';
}
if(canWrite)by('quoteDecision').onsubmit=e=>{
 e.preventDefault();run(async()=>{
  const quantities=Object.fromEntries([...by('billQuantities').querySelectorAll('input')].map(i=>[i.dataset.line,i.value||'0']));
  const result=await request(null,{...(quoteDecision==='order_bill'?{quantities}:{}),action:quoteDecision,quote:selectedQuote.quote_id,date:by('billDate').value});
  await refresh();
  if(result.order)openQuote(catalog.quotes.find(q=>String(q.order_id)===String(result.order)),true);
  if(result.id)await show(result.id);
  by('message').textContent=result.id?'Fattura generata. Prima nota n. '+result.entry+'.':result.order?'Ordine cliente registrato.':'Documento annullato.';
 });
};
async function refresh(){
 catalog=await request();if(by('issuerSave'))by('issuerSave').disabled=false;if(by('xmlPreviewButton'))by('xmlPreviewButton').disabled=false;document.querySelectorAll('[data-new]').forEach(b=>b.disabled=false);
 renderRegister();renderQuotes();
 by('treasury').replaceChildren(...catalog.treasury.map(t=>option(t.codice,t.descri)));
 renderDues();
 if(!catalog.documents.length)by('list').textContent='Nessuna fattura. Puoi registrare il primo documento dai pulsanti in alto.';
}
async function show(id){
 by('detailPanel').hidden=true;doc=await request(id);by('detailPanel').hidden=false;by('settlement').hidden=true;by('formPanel').hidden=true;
 by('reportSource').hidden=!['FAI','AFA'].includes(doc.tipdoc);
 by('reportSource').href='../contabilita/rendiconto/origini/?tipo=invoice&fattura='+encodeURIComponent(doc.id_tes);
 by('docName').textContent=kinds[doc.tipdoc]+' n. '+doc.numfat;
 by('docInfo').textContent=doc.datfat+' · '+(catalog.partners.find(p=>String(p.codice)===String(doc.clfoco))?.name||doc.clfoco)+' · Prima nota n. '+doc.id_con;
 table(by('docLines'),['Descrizione','Quantità','Prezzo','IVA %'],doc.lines.map(l=>[l.descri,Number(l.quanti),eur(l.prelis),Number(l.pervat)]));
 table(by('vatSummary'),['Aliquota','Imponibile','Imposta'],doc.vat.map(v=>[Number(v.periva)+'%',eur(v.imponi),eur(v.impost)]));
 by('total').textContent='Totale documento '+eur(doc.vat.reduce((a,v)=>a+Number(v.imponi)+Number(v.impost),0));
 table(by('journal'),['Conto','Descrizione','Dare','Avere'],doc.journal.map(j=>[j.codcon,j.descri,j.darave==='D'?eur(j.import):'',j.darave==='A'?eur(j.import):'']));
 if(doc.schedule){table(by('schedule'),['Data','Operazione','Importo','Registrazione'],doc.schedule.map(s=>[s.expiry,s.kind==='due'?'Scadenza':s.descri,eur(s.amount),s.entry]));for(const s of doc.schedule.filter(x=>x.journal)){const more=el('details'),summary=el('summary','Scritture del regolamento n. '+s.entry),area=el('div');more.append(summary,area);table(area,['Conto','Descrizione','Dare','Avere'],s.journal.map(j=>[j.codcon,j.descri,j.darave==='D'?eur(j.import):'',j.darave==='A'?eur(j.import):'']));by('schedule').append(more);}}
 else by('schedule').textContent='Rettifica collegata alla partita della fattura originaria.';
 by('residual').textContent=doc.residual!==undefined?'Residuo della fattura: '+eur(doc.residual):'';
 by('actionButtons').replaceChildren(button('Stampa riepilogo',()=>window.print()));
 const allocation=catalog.order_invoices.find(b=>String(b.invoice)===String(doc.id_tes));
 const origin=catalog.quotes.find(q=>(q.invoice && String(q.invoice)===String(doc.id_tes)) || (allocation && String(q.order_id)===String(allocation.order_id)));
 if(origin){
  const label=origin.order_id?'Apri ordine di origine':'Apri preventivo di origine';
  by('actionButtons').append(button(label,()=>{
   by('quotesBox').open=true;
   openQuote(origin,Boolean(origin.order_id));
   by('quoteSheet').scrollIntoView({block:'start'});
  }));
 }
 if(Number(doc.has_xml)){const orig=el('a',doc.tipdoc==='FAI'||doc.tipdoc==='FNC'?'Scarica XML di vendita':'Scarica XML originale');orig.href=main.dataset.api+'?id='+doc.id_tes+'&original=1';by('actionButtons').append(orig);}
 if(doc.datfat.slice(0,4)>='2026'){
  const exchange=el('a','Tentativi SdI e conservazione');
  exchange.href='../adempimenti/sdi/?'+new URLSearchParams({year:doc.datfat.slice(0,4),invoice:doc.id_tes});
  by('actionButtons').append(exchange);
 }
 if(!Number(doc.has_xml)&&canWrite&&['FAI','FNC'].includes(doc.tipdoc)){
 const f=el('form'),lbl=el('label','Codice destinatario privati (7 caratteri)'),field=el('input');field.required=true;field.maxLength=7;field.pattern='[A-Za-z0-9]{7}';field.value=doc.destination||'';lbl.append(field);
 const make=el('button','Genera XML FPR12');f.append(lbl,make,el('p','Il file viene verificato con lo schema XSD e resta disponibile su questa fattura. Non viene inviato.'));
 f.onsubmit=e=>{e.preventDefault();run(async()=>{await request(null,{action:'export_xml',id:doc.id_tes,destination:field.value});await show(doc.id_tes);by('message').textContent='XML generato e verificato. Puoi scaricarlo dal documento.';});};by('actionButtons').append(f);}
 if(Number(doc.id_parent_doc)>0)by('actionButtons').append(button('Apri fattura originaria',()=>run(()=>show(doc.id_parent_doc))));
 if(canWrite&&Number(doc.residual)>0){
 by('actionButtons').append(button(doc.tipdoc==='FAI'?'Registra incasso':'Registra pagamento',()=>prepareSettlement(doc.residual)),
 button('Registra nota di credito',()=>form(doc.tipdoc==='FAI'?'sale':'purchase',doc)));}
 if(doc.original_pdf_url){
  const original=el('a','Scarica originale PDF');original.href=doc.original_pdf_url;by('actionButtons').append(original);
 }
 by('detailPanel').scrollIntoView({block:'start'});
}
function line(){
 const row=el('div');row.className='line';for(const [field,title,val] of [['description','Descrizione',''],['quantity','Quantità','1'],['price','Prezzo unitario (€)','']]){
 const label=el('label',title),i=el('input');i.dataset.field=field;i.required=true;if(field!=='description'){i.type='number';i.min='.01';i.step='.01';}else i.maxLength=100;i.value=val;label.append(i);row.append(label);}
 const label=el('label','IVA'),sel=el('select');sel.dataset.field='vat';catalog.vat.forEach(v=>sel.append(option(v.codice,v.descri)));label.append(sel);row.append(label);
 const accLabel=el('label',side==='sale'?'Conto di ricavo':'Conto di costo'),acc=el('select');acc.dataset.field='account';catalog.accounts.filter(x=>x.side===side).forEach(x=>acc.append(option(x.codice,x.codice+' · '+x.descri)));acc.value=catalog.defaults[side];accLabel.append(acc);row.append(accLabel,button('Rimuovi',()=>{if(by('lines').children.length>1)row.remove();}));by('lines').append(row);
}
function form(s,source=null){
 if(!catalog)return;purchaseReading=null;makingQuote=s==='quote';if(makingQuote)s='sale';side=s;creditSource=source;by('invoice').reset();by('formPanel').hidden=false;by('detailPanel').hidden=true;
 by('formTitle').textContent=source?'Nota di credito · fattura '+source.numfat:s==='sale'?'Nuova fattura di vendita':'Registra fattura di acquisto';
 if(makingQuote)by('formTitle').textContent='Nuovo preventivo di vendita';
 by('confirmDoc').textContent=makingQuote?'Salva preventivo':'Conferma e contabilizza';
 by('dateCaption').textContent='Data documento e registrazione';
 by('documentDateLabel').hidden=true;by('documentDate').disabled=true;by('date').min='';
 by('date').value=today();by('externalLabel').hidden=s==='sale';by('external').required=s==='purchase';
 by('partner').replaceChildren(...catalog.partners.filter(p=>p.side===s).map(p=>option(p.codice,p.name)));
 by('term').replaceChildren(...catalog.terms.map(t=>option(t.codice,t.descri)));by('partner').disabled=!!source;by('term').disabled=!!source;
 if(source){by('partner').value=source.clfoco;by('term').value=source.pagame;}by('lines').replaceChildren();line();if(source&&source.lines.length){by('lines').querySelector('[data-field=account]').value=source.lines[0].codric;by('lines').querySelector('[data-field=vat]').value=source.lines[0].codvat;}by('formPanel').scrollIntoView();
}
document.querySelectorAll('[data-new]').forEach(b=>b.onclick=()=>form(b.dataset.new));
function fillPurchaseReading(job){
 form('purchase');
 purchaseReading=job.id;
 const fields=job.fields;
 by('dateCaption').textContent='Data di registrazione';
 by('documentDateLabel').hidden=false;by('documentDate').disabled=false;
 by('documentDate').value=fields.date?.value || '';
 by('date').min=by('documentDate').value;
 if(fields.number?.value.length<=20)by('external').value=fields.number.value;
 const company=value=>String(value || '').trim().replace(/\s+/g,' ').toLocaleLowerCase('it-IT');
 const suppliers=catalog.partners.filter(row=>row.side==='purchase'&&company(row.name)===company(fields.supplier?.value));
 if(suppliers.length===1)by('partner').value=suppliers[0].codice;
 else {by('partner').prepend(option('','Seleziona il fornitore'));by('partner').value='';}
 by('partner').required=true;
 by('term').prepend(option('','Verifica condizioni di pagamento'));by('term').value='';by('term').required=true;
 if(job.rows.length){
  by('lines').replaceChildren();
  for(const record of job.rows){
   line();
   const row=by('lines').lastElementChild;
   for(const name of ['description','quantity','price'])row.querySelector(`[data-field=${name}]`).value=record[name]||'';
   const vat=row.querySelector('[data-field=vat]');
   const rates=catalog.vat.filter(item=>record.vat!==undefined&&Number(item.aliquo)===Number(record.vat));
   if(rates.length===1)vat.value=rates[0].codice;
   else {vat.prepend(option('','Seleziona IVA'));vat.value='';}
   vat.required=true;
  }
 }
 const total=fields.total ? ' Totale letto: '+eur(fields.total.value)+'.' : '';
 by('message').textContent='Bozza da PDF. Controlla date, fornitore, condizioni di pagamento, righe, conti, IVA e totale prima di contabilizzare.'+total;
}
document.addEventListener('shub:document-reading',event=>{
 const job=event.detail;
 if(job.profile!=='purchase')return;
 if(catalog) fillPurchaseReading(job);
 else pendingPurchaseReading=job;
});
by('documentDate').onchange=()=>{by('date').min=by('documentDate').value;};
by('cancel').onclick=()=>by('formPanel').hidden=true;by('addLine').onclick=line;
by('invoice').onsubmit=e=>{e.preventDefault();run(async()=>{const lines=[...by('lines').children].map(row=>Object.fromEntries([...row.querySelectorAll('[data-field]')].map(i=>[i.dataset.field,i.value])));
 const result=await request(null,{action:makingQuote?'quote_create':creditSource?'credit':'issue',source:creditSource?.id_tes,side,date:by('date').value,partner:by('partner').value,term:by('term').value,number:by('external').value,lines,...(purchaseReading?{purchase_reading:purchaseReading,document_date:by('documentDate').value}:{})});
 await refresh();if(result.quote){by('formPanel').hidden=true;by('quotesBox').open=true;openQuote(catalog.quotes.find(q=>String(q.quote_id)===String(result.quote)));by('quoteSheet').scrollIntoView();by('message').textContent='Preventivo salvato.';return;}await show(result.id);by('message').textContent=result.already_recorded?'La fattura associata al PDF è già contabilizzata.':'Documento contabilizzato. Prima nota n. '+result.entry+'.';});};
by('settlement').onsubmit=e=>{e.preventDefault();run(async()=>{const result=await request(null,{action:'settle',source:doc.id_tes,...(selectedInstallment?{installment:selectedInstallment}:{}),date:by('payDate').value,amount:by('amount').value,treasury:by('treasury').value});await refresh();await show(result.id);by('message').textContent='Regolamento registrato. Prima nota n. '+result.entry+'.';});};
if(by('partnerForm'))by('partnerForm').onsubmit=e=>{e.preventDefault();const f=e.currentTarget;run(async()=>{const result=await request(null,{action:'partner',...Object.fromEntries(new FormData(f))});await refresh();f.reset();f.closest('details').open=false;form(result.side);by('partner').value=result.partner;by('message').textContent='Anagrafica disponibile per il documento.';});};
let xmlInput=null;
if(by('xmlRead')){
 const clearPreview=()=>{xmlInput=null;by('xmlConfirm').hidden=true;};by('xmlFile').onchange=clearPreview;
 by('xmlRead').onsubmit=e=>{e.preventDefault();run(async()=>{clearPreview();const f=by('xmlFile').files[0];if(!f||f.size>524288)throw Error('Seleziona un file XML fino a 512 KiB.');
 const raw=new Uint8Array(await f.arrayBuffer());let text='';for(let i=0;i<raw.length;i+=8192)text+=String.fromCharCode(...raw.subarray(i,i+8192));const encoded=btoa(text);
 const p=await request(null,{action:'preview_xml',xml:encoded});if(by('xmlFile').files[0]!==f)return;xmlInput=encoded;
 by('xmlHeading').textContent=p.supplier.name+' · Fattura '+p.number;by('xmlInfo').textContent=p.date+' · Totale '+eur(p.total)+' · Il fornitore verrà associato o creato alla conferma.';
 by('xmlDates').textContent='Scadenze: '+p.payments.map(x=>x.date+' · '+eur(x.amount)).join('; ');
 table(by('xmlRows'),['Descrizione','Quantità','Prezzo','IVA %','Conto di costo'],p.lines.map(l=>{const select=el('select');select.setAttribute('aria-label','Conto di costo per '+l.description);catalog.accounts.filter(a=>a.side==='purchase').forEach(a=>select.append(option(a.codice,a.codice+' · '+a.descri)));select.value=catalog.defaults.purchase;return [l.description,l.quantity,eur(l.price),l.rate,select];}));
 by('xmlDate').value=today()<p.date?p.date:today();by('xmlDate').min=p.date;by('xmlConfirm').hidden=false;});};
 by('xmlConfirm').onsubmit=e=>{e.preventDefault();run(async()=>{if(!xmlInput)throw Error('Rileggi il file.');const r=await request(null,{action:'import_xml',xml:xmlInput,registration_date:by('xmlDate').value,accounts:Array.from(by('xmlRows').querySelectorAll('select'),s=>s.value)});clearPreview();by('xmlRead').reset();by('xmlBox').open=false;await refresh();await show(r.id);by('message').textContent='XML contabilizzato: originale e rate salvati.';});};
}
if(by('issuerForm'))by('issuerForm').onsubmit=e=>{e.preventDefault();const f=e.currentTarget;run(async()=>{await request(null,{action:'issuer_profile',...Object.fromEntries(new FormData(f))});by('issuerBox').open=false;by('message').textContent='Profilo di emissione salvato.';});};
run(async()=>{await refresh();if(pendingPurchaseReading){fillPurchaseReading(pendingPurchaseReading);pendingPurchaseReading=null;return;}const params=new URLSearchParams(location.search);if(canWrite&&params.get('nuova')==='vendita'){form('sale');by('formPanel').scrollIntoView();return;}const docId=params.get('documento');if(docId&&/^\d+$/.test(docId))await show(docId);});
