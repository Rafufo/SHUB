<?php
// stdin contains only HTML rendered by the server's document templates.
require_once dirname(__DIR__, 2).'/vendor/gazie/vendor/tecnickcom/tcpdf/tcpdf.php';
$pdf = new TCPDF('P', 'mm', 'A4', true, 'UTF-8', false, true);
$pdf->SetCreator('SHUB');
$pdf->SetTitle('Bilancio annuale ETS');
$pdf->setPrintHeader(false);
$pdf->setPrintFooter(false);
$pdf->SetMargins(14, 12, 14);
$pdf->SetAutoPageBreak(true, 14);
$pdf->SetFont('dejavusans', '', 8);
$pdf->AddPage();
$pdf->writeHTML(stream_get_contents(STDIN));
echo $pdf->Output('bilancio.pdf', 'S');
