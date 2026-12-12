<?php
declare(strict_types=1);
require __DIR__ . '/app_bootstrap.php';
header('Content-Type: application/json');
if (!hash_equals('2e002dd81a465bfdbe617aaef1f403a8', (string)($_GET['k'] ?? ''))) { http_response_code(403); exit(json_encode(['ok'=>false])); }
$token=(string)cfg('meta.access_token',''); $ver=(string)cfg('meta.api_version','v21.0');
$orig='52719153061617';
function req($method,$path,$params=[]){
 global $token,$ver;
 $url="https://graph.facebook.com/$ver/$path";
 $params['access_token']=$token;
 if($method==='GET'){$url.='?'.http_build_query($params);}
 $ch=curl_init($url); curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>60]);
 if($method==='POST'){curl_setopt($ch,CURLOPT_POST,true);curl_setopt($ch,CURLOPT_POSTFIELDS,http_build_query($params));}
 $raw=curl_exec($ch); $code=curl_getinfo($ch,CURLINFO_RESPONSE_CODE); curl_close($ch);
 return [$code,json_decode((string)$raw,true)];
}
function snap($cid){
 [$c,$camp]=req('GET',$cid,['fields'=>'name,status,effective_status,objective,lifetime_budget,daily_budget,buying_type']);
 [$c2,$sets]=req('GET',"$cid/adsets",['fields'=>'name,status,effective_status,lifetime_budget,daily_budget,start_time,end_time,targeting,optimization_goal','limit'=>50]);
 $out=['campaign'=>$camp,'adsets'=>[]];
 foreach(($sets['data']??[]) as $s){
   [$c3,$ads]=req('GET',$s['id'].'/ads',['fields'=>'name,status,effective_status,creative{id}','limit'=>50]);
   $s['ads']=$ads['data']??[]; $out['adsets'][]=$s;
 }
 return $out;
}
$mode=$_GET['mode']??'check';
if($mode==='check'){ echo json_encode(['ok'=>true,'orig'=>snap($orig)]); exit; }
if($mode==='verify'){ echo json_encode(['ok'=>true,'orig'=>snap($orig),'dup'=>snap((string)$_GET['id'])]); exit; }
if($mode==='run'){
 $before=snap($orig);
 // deep copy, paused first for verification
 [$code,$copy]=req('POST',"$orig/copies",['deep_copy'=>'true','status_option'=>'PAUSED']);
 if(empty($copy['copied_campaign_id']) && empty($copy['id'])){ echo json_encode(['ok'=>false,'step'=>'copy','code'=>$code,'resp'=>$copy]); exit; }
 $dup=(string)($copy['copied_campaign_id']??$copy['id']);
 $dsnap=snap($dup);
 $adCount=0; foreach($dsnap['adsets'] as $s){$adCount+=count($s['ads']);}
 $budget=$dsnap['campaign']['lifetime_budget']??null;
 if(count($dsnap['adsets'])!==1 || $adCount!==4 || (string)$budget!=='8000'){
   echo json_encode(['ok'=>false,'step'=>'verify_structure','dup_id'=>$dup,'dup'=>$dsnap]); exit;
 }
 // activate ads, adset, campaign
 $acts=[];
 foreach($dsnap['adsets'] as $s){ foreach($s['ads'] as $a){ [$ac,$ar]=req('POST',$a['id'],['status'=>'ACTIVE']); $acts[$a['id']]=$ar; } }
 foreach($dsnap['adsets'] as $s){ [$ac,$ar]=req('POST',$s['id'],['status'=>'ACTIVE']); $acts[$s['id']]=$ar; }
 [$ac,$ar]=req('POST',$dup,['status'=>'ACTIVE']); $acts[$dup]=$ar;
 $after=snap($dup);
 if(($after['campaign']['status']??'')!=='ACTIVE'){
   echo json_encode(['ok'=>false,'step'=>'activate','dup_id'=>$dup,'acts'=>$acts,'dup'=>$after]); exit;
 }
 // pause original campaign only
 [$pc,$pr]=req('POST',$orig,['status'=>'PAUSED']);
 echo json_encode(['ok'=>true,'dup_id'=>$dup,'copy_resp'=>$copy,'before'=>$before,'dup'=>$after,'pause_orig'=>[$pc,$pr],'orig_after'=>snap($orig)]);
 exit;
}

if($mode==='run2'){
 $before=snap($orig); $os=$before['adsets'][0];
 // 1 campaign shallow copy
 [$code,$copy]=req('POST',"$orig/copies",['deep_copy'=>'false','status_option'=>'PAUSED']);
 $dup=(string)($copy['copied_campaign_id']??$copy['id']??'');
 if($dup===''){echo json_encode(['ok'=>false,'step'=>'camp_copy','code'=>$code,'resp'=>$copy]);exit;}
 // 2 adset copy into dup
 [$code2,$scopy]=req('POST',$os['id'].'/copies',['campaign_id'=>$dup,'deep_copy'=>'false','status_option'=>'PAUSED']);
 $dset=(string)($scopy['copied_adset_id']??$scopy['id']??'');
 if($dset===''){echo json_encode(['ok'=>false,'step'=>'adset_copy','dup_id'=>$dup,'code'=>$code2,'resp'=>$scopy]);exit;}
 // 3 ads copy each
 $newAds=[];
 foreach($os['ads'] as $a){
   [$ac,$acopy]=req('POST',$a['id'].'/copies',['adset_id'=>$dset,'status_option'=>'PAUSED']);
   $nid=(string)($acopy['copied_ad_id']??$acopy['id']??'');
   if($nid===''){echo json_encode(['ok'=>false,'step'=>'ad_copy','src'=>$a['id'],'dup_id'=>$dup,'dset'=>$dset,'code'=>$ac,'resp'=>$acopy,'done'=>$newAds]);exit;}
   $newAds[]=$nid;
 }
 $dsnap=snap($dup); $adCount=0; foreach($dsnap['adsets'] as $x){$adCount+=count($x['ads']);}
 if(count($dsnap['adsets'])!==1||$adCount!==4||(string)($dsnap['campaign']['lifetime_budget']??'')!=='8000'){
   echo json_encode(['ok'=>false,'step'=>'verify','dup_id'=>$dup,'dup'=>$dsnap]);exit;}
 // activate ads, adset, campaign
 foreach($dsnap['adsets'] as $x){foreach($x['ads'] as $a){req('POST',$a['id'],['status'=>'ACTIVE']);}}
 req('POST',$dset,['status'=>'ACTIVE']); req('POST',$dup,['status'=>'ACTIVE']);
 $after=snap($dup);
 if(($after['campaign']['status']??'')!=='ACTIVE'){echo json_encode(['ok'=>false,'step'=>'activate','dup_id'=>$dup,'dup'=>$after]);exit;}
 // pause original all levels: ads, adset, campaign
 foreach($os['ads'] as $a){req('POST',$a['id'],['status'=>'PAUSED']);}
 req('POST',$os['id'],['status'=>'PAUSED']); req('POST',$orig,['status'=>'PAUSED']);
 echo json_encode(['ok'=>true,'dup_id'=>$dup,'dup'=>$after,'orig_after'=>snap($orig)]);
 exit;
}

echo json_encode(['ok'=>false,'error'=>'bad mode']);
