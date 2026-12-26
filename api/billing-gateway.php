<?php
declare(strict_types=1);
function cbBillingConfigured(): bool { return (bool)preg_match('/^[a-f0-9]{64}$/D', (string)getenv('CB_BILLING_GATEWAY_TOKEN')); }
function cbBillingRead(string $path, bool $pdf=false): array {
    if (!cbBillingConfigured()) return ['status'=>503];
    if ($path !== '/v1/billing' && !preg_match('~^/v1/billing/invoices/[A-Za-z0-9_-]{1,80}/pdf$~D',$path)) return ['status'=>404];
    $context=stream_context_create(['http'=>['method'=>'GET','header'=>['Authorization: Bearer '.getenv('CB_BILLING_GATEWAY_TOKEN'),'Accept: '.($pdf?'application/pdf':'application/json')],'timeout'=>12,'follow_location'=>0,'ignore_errors'=>true], 'ssl'=>['verify_peer'=>true,'verify_peer_name'=>true]]);
    $fp=@fopen('https://billing-gateway.chefblick.de'.$path,'rb',false,$context); if(!$fp) return ['status'=>503];
    $meta=stream_get_meta_data($fp); $headers=$meta['wrapper_data']??[]; $code=0;$type='';foreach($headers as $header){if(preg_match('~^HTTP/\S+ (\d+)~',$header,$m))$code=(int)$m[1];if(stripos($header,'Content-Type:')===0)$type=trim(substr($header,13));}
    if($code!==200){fclose($fp);return ['status'=>$code===404?404:503];}
    $max=$pdf?15*1024*1024:8*1024*1024;$body=stream_get_contents($fp,$max+1);fclose($fp);if($body===false||strlen($body)>$max)return ['status'=>503];
    if($pdf)return str_starts_with($body,'%PDF-')&&str_contains($type,'application/pdf')?['status'=>200,'pdf'=>$body]:['status'=>503];
    $result=json_decode($body,true);if(!is_array($result)||($result['connected']??false)!==true||!is_array($result['invoices']??null)||!is_array($result['upcoming']??null))return ['status'=>503];return ['status'=>200,'data'=>$result];
}
