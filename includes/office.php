<?php
function office_mobile(string $phone): ?string {
    $phone=strtr(trim($phone),array_combine(preg_split('//u','০১২৩৪৫৬৭৮৯',-1,PREG_SPLIT_NO_EMPTY),range(0,9)));
    $n=preg_replace('/[\s()-]+/','',$phone);
    return preg_match('/^(?:(?:\+|00)?88)?(01[3-9][0-9]{8})$/D',$n,$m)?$m[1]:null;
}
function office_h($s):string {return htmlspecialchars((string)$s,ENT_QUOTES,'UTF-8');}
