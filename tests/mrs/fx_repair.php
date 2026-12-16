<?php
/* 잘리거나 뒤섞인 로그 견본 (사용자 지시 2026-12-15 "로그가 중간에 잘리거나 명령어 출력이 뒤섞이거나 … 보정하여 파서하고,
   구별 불가능하고 논리적으로 이해가 안 되는 경우에는 무시"). 규칙 시험·전 과정 시험이 함께 씀.
   fx_repair_clean() = 온전한 cDOT 로그, fx_repair_logs() = 이름 => 망가진 로그 */
function fx_repair_clean($host = 'cl1') {
    $P = "$host::> ";
    return "{$P}version\nNetApp Release 9.13.1P5: Wed Jun 19 12:23:45 UTC 2024\n\n"
        . "{$P}storage aggregate show\n\nAggregate     Size Available Used% State   #Vols  Nodes            RAID Status\n--------- -------- --------- ----- ------- ------ ---------------- ------------\n"
        . "aggr0_n1     1.62TB   78.55GB   95% online       1 cl1-01           raid_dp,\n                                                                   normal\n"
        . "aggr1_data   20.00TB   5.00TB   75% online      12 cl1-01           raid_dp,\n                                                                   normal\n"
        . "aggr2_data   10.00TB   9.00TB   10% online       3 cl1-02           raid_dp,\n                                                                   normal\n3 entries were displayed.\n\n"
        . "{$P}volume show\nVserver   Volume       Aggregate    State      Type       Size  Available Used%\n--------- ------------ ------------ ---------- ---- ---------- ---------- -----\n"
        . "svm1      vol_a        aggr1_data   online     RW         10TB     2.00TB   80%\nsvm1      vol_b        aggr2_data   online     RW          1TB    900.0GB   12%\n2 entries were displayed.\n\n"
        . "{$P}df -h\nFilesystem               total       used      avail capacity  Mounted on                 Vserver\n"
        . "/vol/vol0/              5618GB       59GB     5559GB       1%  ---                        cl1-01\n/vol/vol0/              5618GB       61GB     5557GB       1%  ---                        cl1-02\n"
        . "/vol/vol_a/             9.50TB     7.60TB     1.90TB       80%  /vol_a                     svm1\n/vol/vol_a/.snapshot   512.0GB    100.0GB    412.0GB       20%  /vol_a/.snapshot           svm1\n4 entries were displayed.\n\n"
        . "{$P}df -i\nFilesystem               iused      ifree  %iused  Mounted on                 Vserver\n/vol/vol_a/            900000     100000     90%  /vol_a                     svm1\n1 entries were displayed.\n\n"
        . "{$P}system node show\nNode      Health Eligibility Uptime        Model       Owner    Location\n--------- ------ ----------- ------------- ----------- -------- ---------------\n"
        . "cl1-01    true   true        100 days 01:00 AFF-A250\ncl1-02    true   true        100 days 01:00 AFF-A250\n2 entries were displayed.\n\n"
        . "{$P}cluster date show\nNode      Date                     Time zone\n--------- ------------------------ -------------------------\ncl1-01    12/14/2026 10:00:00 +09:00 Asia/Seoul\n";
}
function fx_repair_part($c, $from, $to) { $i = strpos($c, $from); $j = strpos($c, $to, $i + 1); return substr($c, $i, $j - $i); }
function fx_repair_logs() {
    $c = fx_repair_clean(); $o = [];
    // ① 뒤 명령 출력이 먼저: aggregate show 자리에 volume show 출력, volume show 자리에 aggregate 출력
    $ag = fx_repair_part($c, 'cl1::> storage aggregate show', 'cl1::> volume show'); $vo = fx_repair_part($c, 'cl1::> volume show', 'cl1::> df -h');
    $o['swap'] = str_replace([$ag, $vo], ["cl1::> storage aggregate show\n" . explode("\n", $vo, 2)[1], "cl1::> volume show\n" . explode("\n", $ag, 2)[1]], $c);
    // ② 출력 줄 중간에 다음 프롬프트가 붙음 (aggr2_data 줄이 잘림)
    $o['glued'] = str_replace("aggr2_data   10.00TB   9.00TB   10% online       3 cl1-02           raid_dp,\n                                                                   normal\n3 entries were displayed.\n\ncl1::> volume show", "aggr2_data   10.00TB   9.0cl1::> volume show", $c);
    // ③ 로그 끝이 표 중간에서 잘림
    $o['trunc'] = substr($c, 0, strpos($c, '/vol/vol_a/.snapshot')) . '/vol/vol_b/             950GB     1';
    // ④ 사용률이 크기·여유와 맞지 않음 (20TB 중 5TB 여유인데 15%)
    $o['sum'] = str_replace('aggr1_data   20.00TB   5.00TB   75%', 'aggr1_data   20.00TB   5.00TB   15%', $c);
    // ⑤ 한 표 안에 같은 볼륨이 다른 값으로 두 번
    $o['dup'] = str_replace("svm1      vol_b        aggr2_data   online     RW          1TB    900.0GB   12%", "svm1      vol_b        aggr2_data   online     RW          1TB    900.0GB   12%\nsvm1      vol_a        aggr1_data   online     RW         20TB     2.00TB   90%", $c);
    // ⑥ 볼륨 줄 하나가 aggregate 표 안에 섞임
    $o['inter'] = str_replace("aggr2_data   10.00TB", "svm1      vol_c        aggr2_data   online     RW          2TB      1.00TB   50%\naggr2_data   10.00TB", $c);
    // ⑦ 명령어가 프롬프트 다음 줄에 / 프롬프트가 두 번 / 명령어 뒤에 표 머리줄이 붙음
    $o['prompt'] = str_replace(["cl1::> volume show\n", "cl1::> df -h\nFilesystem"], ["cl1::> \nvolume show\n", "cl1::> cl1::> df -hFilesystem"], $c);
    // ⑧ aggregate 출력이 명령 줄보다 먼저(로그 맨 앞) 나오고, 명령 줄 아래는 비어 있음
    $o['early'] = explode("\n", $ag, 2)[1] . str_replace($ag, "cl1::> storage aggregate show\n\n", $c);
    // ⑨ aggregate 명령 줄이 아예 없고 출력만 다른 명령(df -i) 출력 뒤에 섞임
    $o['nocmd'] = str_replace([$ag, "1 entries were displayed.\n\n"], ['', "1 entries were displayed.\n\n" . explode("\n", $ag, 2)[1]], $c);
    return $o;
}
