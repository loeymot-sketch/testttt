<?php
// ESC @ (init) n'a PAS de paramètre : le traiter en premier, sinon il avale l'ESC suivant.
$b = base64_decode(file_get_contents($argv[1]));
$s = preg_replace('/\x1B\x40|\x1B[taEd!-].|\x1D[!B].|\x1DV.(\d)?/s', '', $b);
echo preg_replace('/[\x00-\x09\x0B-\x1F]/', '', (string) iconv('CP858', 'UTF-8//IGNORE', (string) $s)), "\n";
