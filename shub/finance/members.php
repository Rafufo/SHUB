<?php
function memberIdentity($a) {
    $tax=strtoupper(trim($a['tax']??''));
    checkInput(preg_match('/^(?:[0-9]{11}|[A-Z0-9]{16})$/D',$tax),'Indicare un codice fiscale.');
    return [$tax,grantText($a['name']??'',50),grantText($a['category']??'',50)];
}

function memberRegister() {
    $terms=rows("SELECT id,member_id,starts,category,admission_ref,ends,exit_kind,exit_ref FROM shub_member_term
        UNION ALL SELECT 0,s.id,s.admitted,s.category,'',NULL,NULL,NULL FROM shub_soci s
        WHERE NOT EXISTS (SELECT 1 FROM shub_member_term t WHERE t.member_id=s.id AND t.starts=s.admitted)
        ORDER BY starts,id");
    $members=rows("SELECT s.id,TRIM(CONCAT_WS(' ',a.ragso1,NULLIF(a.ragso2,''))) AS name,a.codfis AS tax
        FROM shub_soci s JOIN gaz_anagra a ON a.id=s.person_id ORDER BY name,s.id");
    $intervals=[];
    foreach($terms as $term)$intervals[$term['member_id']][]=$term;
    foreach($members as &$member)$member['terms']=$intervals[$member['id']];
    unset($member);
    return ['members'=>$members,'applications'=>rows('SELECT * FROM shub_member_application ORDER BY received DESC,id DESC')];
}

function admitMember($application,$day,$reference) {
    global $link;
    $people=rows('SELECT id FROM gaz_anagra WHERE codfis=?',[$application['tax']]);
    checkInput(count($people)<=1,'Il codice fiscale identifica più anagrafiche contabili.');
    if($people)$person=$people[0]['id'];
    else{
        gaz_dbi_insert_anagra(['ragso1'=>$application['name'],'codfis'=>$application['tax'],'country'=>'IT']);
        $person=gaz_dbi_last_id();
    }
    $member=one('SELECT id FROM shub_soci WHERE person_id=?',[$person]);
    if(!$member){
        $link->execute_query('INSERT INTO shub_soci(person_id,category,admitted) VALUES(?,?,?)',[$person,$application['category'],$day]);
        $id=$link->insert_id;
    }else{
        $id=$member['id'];
        $last=one('SELECT ends FROM shub_member_term WHERE member_id=? ORDER BY starts DESC LIMIT 1',[$id]);
        checkInput($last && $last['ends'] && $day>$last['ends'],'Il socio ha già un periodo attivo o la data precede la cessazione.');
    }
    $link->execute_query('INSERT INTO shub_member_term(member_id,starts,category,admission_ref) VALUES(?,?,?,?)',
        [$id,$day,$application['category'],$reference]);
    return $id;
}

function writeMembers($a) {
    global $link;
    $operation=$a['action'];$day=feeDate($a['date']??'');
    checkInput($day<=(new DateTimeImmutable('now',new DateTimeZone('Europe/Rome')))->format('Y-m-d'),'Indicare una data effettiva.');
    $reference=grantText($a['reference']??'',200);
    if($operation==='member_apply'){
        [$tax,$name,$category]=memberIdentity($a);
        checkInput(!one("SELECT id FROM shub_member_application WHERE tax=? AND (status='pending' OR (appeal IS NOT NULL AND appeal_decision IS NULL))",[$tax]),'Esiste già una pratica da decidere.');
        $link->execute_query('INSERT INTO shub_member_application(tax,name,category,received,source) VALUES(?,?,?,?,?)',[$tax,$name,$category,$day,$reference]);
        return ['id'=>$link->insert_id];
    }
    if($operation==='member_leave'){
        $id=(int)($a['member']??0);$kind=$a['kind']??'';
        checkInput(in_array($kind,['resigned','excluded','deceased'],true),'Scegli il motivo della cessazione.');
        $member=one('SELECT * FROM shub_soci WHERE id=?',[$id]);
        checkInput($member,'Socio non disponibile.');
        $term=one('SELECT * FROM shub_member_term WHERE member_id=? ORDER BY starts DESC LIMIT 1',[$id]);
        checkInput(($term ? !$term['ends'] && $day>=$term['starts'] : $day>=$member['admitted']),'Il periodo è già cessato o la data è precedente all’ammissione.');
        if($term)$link->execute_query('UPDATE shub_member_term SET ends=?,exit_kind=?,exit_ref=? WHERE id=?',[$day,$kind,$reference,$term['id']]);
        else $link->execute_query("INSERT INTO shub_member_term(member_id,starts,category,admission_ref,ends,exit_kind,exit_ref) VALUES(?,?,?,'',?,?,?)",[$id,$member['admitted'],$member['category'],$day,$kind,$reference]);
        return ['member'=>$id];
    }
    $id=(int)($a['application']??0);
    $application=one('SELECT * FROM shub_member_application WHERE id=?',[$id]);
    checkInput($application && $day>=$application['received'],'Domanda assente o data incoerente.');
    if($operation==='member_notify'){
        checkInput($application['decision'] && !$application['notified'] && $day>=$application['decision'],'Comunicazione già registrata o decisione assente.');
        $link->execute_query('UPDATE shub_member_application SET notified=?,notice_ref=? WHERE id=?',[$day,$reference,$id]);
    }elseif($operation==='member_appeal'){
        checkInput($application['status']==='refused' && !$application['appeal'] && $application['notified'] && $day>=$application['notified'],'Serve un rigetto comunicato e senza riesame aperto.');
        $link->execute_query('UPDATE shub_member_application SET appeal=?,appeal_ref=? WHERE id=?',[$day,$reference,$id]);
    }else{
        $appeal=$operation==='member_review';$outcome=$a['outcome']??'';
        checkInput(in_array($outcome,['admitted','refused'],true),'Scegli l’esito.');
        checkInput($appeal ? $application['appeal'] && !$application['appeal_decision'] && $day>=$application['appeal'] : $application['status']==='pending','La domanda è già decisa o il riesame non è disponibile.');
        $reason=grantText($a['reason']??'',500);
        $member=$outcome==='admitted'?admitMember($application,$day,$reference):null;
        if($appeal)$link->execute_query('UPDATE shub_member_application SET appeal_decision=?,appeal_outcome=?,appeal_decision_ref=?,appeal_reason=?,member_id=? WHERE id=?',[$day,$outcome,$reference,$reason,$member,$id]);
        else $link->execute_query('UPDATE shub_member_application SET status=?,decision=?,ref=?,reason=?,member_id=? WHERE id=?',[$outcome,$day,$reference,$reason,$member,$id]);
    }
    return ['id'=>$id];
}
