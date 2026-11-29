<?php
function loanCents($v){if(is_scalar($v)&&preg_match('/^0(?:\.0{1,2})?$/D',(string)$v))return 0;return feeAmount($v);}
function loanParts(){
    return 'SELECT d.*,d.capital-COALESCE(t.cap,0) AS capital_due,d.interest-COALESCE(t.intr,0) AS interest_due FROM shub_loan_due d LEFT JOIN (SELECT part,SUM(capital) AS cap,SUM(interest) AS intr FROM shub_loan_move WHERE part IS NOT NULL AND reversal IS NULL GROUP BY part)t ON t.part=d.id';
}
function loanCatalog(){
    global $admin_aziend;
    return ['loans'=>rows('SELECT l.*,m.reversal FROM shub_loan l JOIN shub_loan_move m ON m.loan=l.id AND m.part IS NULL ORDER BY l.id DESC'),
        'parts'=>rows(loanParts().' ORDER BY d.due,d.id'),
        'moves'=>rows('SELECT m.*,c.descri AS method FROM shub_loan_move m JOIN gaz_001clfoco c ON c.codice=m.treasury ORDER BY m.id DESC'),
        'accounts'=>rows('SELECT codice,descri FROM gaz_001clfoco WHERE codice DIV 100000000 IN (2,3) AND MOD(codice,1000000)>0 AND COALESCE(id_anagra,0)=0 ORDER BY codice'),
        'treasury'=>rows('SELECT codice,descri FROM gaz_001clfoco WHERE codice=? OR (codice DIV 1000000=? AND MOD(codice,1000000)>0) ORDER BY codice',[$admin_aziend['cassa_'],$admin_aziend['masban']])];
}
function loanWrite($a){
    global $link,$admin_aziend;
    $action=$a['action'];$date=feeDate($a['date']??'');$reverse=$action==='loan_reverse';
    $cash=(int)($a['treasury']??0);
    if($action==='loan_open'){
        $lender=grantText($a['lender']??'',100);$ref=grantText($a['ref']??'',80);$capital=feeAmount($a['capital']??'');$interest=0;$draw=true;$part=null;
        $debt=(int)($a['debt']??0);$cost=(int)($a['cost']??0);
        foreach([[$debt,2],[$cost,3]] as [$account,$group])checkInput(one('SELECT codice FROM gaz_001clfoco WHERE codice=? AND codice DIV 100000000=? AND MOD(codice,1000000)>0 AND COALESCE(id_anagra,0)=0',[$account,$group]),'Conto del debito o degli interessi non valido.');
        checkInput(!one('SELECT id FROM shub_loan WHERE lender=? AND contract_ref=?',[$lender,$ref]),'Contratto già registrato per questo finanziatore.');
        $parts=$a['parts']??[];checkInput(is_array($parts)&&array_is_list($parts)&&count($parts)>0&&count($parts)<=600,'Indicare da 1 a 600 rate.');
        $clean=[];$sum=0;$previous=$date;
        foreach($parts as $p){$due=feeDate($p['due']??'');$cap=loanCents($p['capital']??'');$intr=loanCents($p['interest']??'');
            checkInput($due>=$previous&&($cap+$intr)>0,'Le rate devono essere positive e in ordine di data.');$previous=$due;$sum+=$cap;$clean[]=[$due,$cap/100,$intr/100];}
        checkInput($sum===$capital,'La somma delle quote capitale deve coincidere con il capitale ricevuto.');
        $link->execute_query('INSERT INTO shub_loan(lender,contract_ref,received,capital,debt_account,interest_account) VALUES(?,?,?,?,?,?)',[$lender,$ref,$date,$capital/100,$debt,$cost]);$loan=$link->insert_id;
        foreach($clean as $i=>$p)$link->execute_query('INSERT INTO shub_loan_due(loan,seq,due,capital,interest) VALUES(?,?,?,?,?)',[$loan,$i+1,...$p]);
    }elseif($reverse){
        $m=one('SELECT m.*,l.debt_account,l.interest_account FROM shub_loan_move m JOIN shub_loan l ON l.id=m.loan WHERE m.id=?',[(int)($a['movement']??0)]);
        checkInput($m&&!$m['reversal']&&$date>=$m['posted'],'Movimento assente, già stornato o data non valida.');
        $loan=$m['loan'];$part=$m['part'];$draw=$part===null;$debt=$m['debt_account'];$cost=$m['interest_account'];$cash=$m['treasury'];$capital=loanCents($m['capital']);$interest=loanCents($m['interest']);$reason=grantText($a['reason']??'',160);
        if($draw)checkInput(!one('SELECT id FROM shub_loan_move WHERE loan=? AND part IS NOT NULL AND (reversal IS NULL OR reversed_on>?)',[$loan,$date]),'Stornare prima i pagamenti delle rate, rispettando le date.');
    }else{
        $part=(int)($a['part']??0);$p=one(loanParts().' WHERE d.id=?',[$part]);checkInput($p,'Rata inesistente.');$loan=$p['loan'];
        $l=one('SELECT l.* FROM shub_loan l JOIN shub_loan_move m ON m.loan=l.id AND m.part IS NULL AND m.reversal IS NULL WHERE l.id=?',[$loan]);checkInput($l&&$date>=$l['received'],'Prestito stornato o data precedente all’erogazione.');
        $debt=$l['debt_account'];$cost=$l['interest_account'];$capital=loanCents($a['capital']??'');$interest=loanCents($a['interest']??'');$draw=false;
        checkInput($capital+$interest>0&&$capital<=loanCents($p['capital_due'])&&$interest<=loanCents($p['interest_due']),'Capitale o interessi superiori al residuo della rata, oppure pagamento nullo.');
    }
    checkInput(one('SELECT codice FROM gaz_001clfoco WHERE codice=? AND (codice=? OR (codice DIV 1000000=? AND MOD(codice,1000000)>0))',[$cash,$admin_aziend['cassa_'],$admin_aziend['masban']]),'Tesoreria non valida.');
    $entry=tesmovInsert(['caucon'=>$reverse?'SPR':($draw?'PRE':'RPR'),'descri'=>($reverse?'Storno ':'').($draw?'Erogazione ':'Rata ').'prestito '.$loan,'datreg'=>$date,'datdoc'=>$date,'numdoc'=>'P'.$loan]);
    $bankDebit=$draw!==$reverse;
    rigmocInsert(['id_tes'=>$entry,'darave'=>$bankDebit?'D':'A','codcon'=>$cash,'import'=>($capital+$interest)/100]);
    if($capital)rigmocInsert(['id_tes'=>$entry,'darave'=>$bankDebit?'A':'D','codcon'=>$debt,'import'=>$capital/100]);
    if($interest)rigmocInsert(['id_tes'=>$entry,'darave'=>$bankDebit?'A':'D','codcon'=>$cost,'import'=>$interest/100]);
    journal($entry);
    if($reverse){$link->execute_query('UPDATE shub_loan_move SET reversal=?,reversed_on=?,reason=? WHERE id=?',[$entry,$date,$reason,$m['id']]);return ['entry'=>$entry];}
    $link->execute_query('INSERT INTO shub_loan_move(loan,part,posted,capital,interest,treasury,entry_id) VALUES(?,?,?,?,?,?,?)',[$loan,$part,$date,$capital/100,$interest/100,$cash,$entry]);return ['loan'=>$loan,'movement'=>$link->insert_id,'entry'=>$entry];
}
