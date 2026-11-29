<?php
// Read current open positions from their authoritative subledgers, without posting.
function agendaCatalog() {
    global $link;
    $link->begin_transaction(MYSQLI_TRANS_START_READ_ONLY);
    try {
        $result=[
            'invoice'=>openInstallments(),
            'fee'=>rows('SELECT * FROM ('.feePositions().') q WHERE residual>0'),
            'grant'=>rows('SELECT * FROM ('.grantParts().') q WHERE residual>0'),
            'loan'=>rows('SELECT q.*,l.lender,l.contract_ref FROM ('.loanParts().') q JOIN shub_loan l ON l.id=q.loan JOIN shub_loan_move m ON m.loan=l.id AND m.part IS NULL AND m.reversal IS NULL WHERE q.capital_due+q.interest_due>0'),
            'staff'=>rows('SELECT * FROM ('.staffDues().') q WHERE remaining>0'),
            'volunteer'=>rows('SELECT * FROM ('.volunteerClaims().') q WHERE remaining>0 AND reversal IS NULL'),
        ];
        $link->commit();return $result;
    } catch(Throwable $e) {$link->rollback();throw $e;}
}
