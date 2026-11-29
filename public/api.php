<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');header('X-Content-Type-Options: nosniff');
if(!is_file(dirname(__DIR__).'/vendor/autoload.php'))respondUnavailable();
function respondUnavailable(): never { http_response_code(503);echo '{"error":"Servidor em configuração. Instale as dependências PHP e configure as credenciais."}';exit; }
require dirname(__DIR__).'/src/bootstrap.php';
require dirname(__DIR__).'/src/booking.php';
require dirname(__DIR__).'/src/spaces.php';
require dirname(__DIR__).'/src/users.php';
require dirname(__DIR__).'/src/payments.php';
require dirname(__DIR__).'/src/reservations.php';
date_default_timezone_set('America/Sao_Paulo');
try {
 $action=$_GET['action']??'';$method=$_SERVER['REQUEST_METHOD'];
 if($action==='spaces'&&$method==='GET'){$rows=database()->query('SELECT * FROM spaces WHERE active=1 AND is_demo=0 ORDER BY id DESC')->fetchAll(PDO::FETCH_ASSOC);respond(array_map('publicSpace',$rows));}
 if($action==='webhook') {
  if($method!=='POST')respond(['error'=>'Método não permitido.'],405);
  $id=webhookPaymentId($_SERVER['QUERY_STRING']??'',$_SERVER['HTTP_X_SIGNATURE']??'',$_SERVER['HTTP_X_REQUEST_ID']??'',env('MP_WEBHOOK_SECRET'));
  if($id===null)respond(['error'=>'Assinatura inválida.'],401);
  $payment=mp('/v1/payments/'.rawurlencode($id));$reference=$payment['external_reference']??'';
  $pdo=database();$q=$pdo->prepare('SELECT * FROM reservations WHERE id=?');$q->execute([$reference]);$reservation=$q->fetch(PDO::FETCH_ASSOC);
  if(!$reservation)respond(['received'=>true]);
  if(!paymentMatchesReservation($payment,$reservation,$id,env('MP_SANDBOX','true')==='true'))respond(['error'=>'Pagamento inconsistente.'],400);
  $next=reservationStatusForPayment((string)($payment['status']??''),(string)$reservation['status']);
  if($next==='approved'&&$reservation['status']==='cancelled'&&reservationPeriodTaken($pdo,$reservation)){
   $q=$pdo->prepare('UPDATE reservations SET payment_id=? WHERE id=?');$q->execute([$id,$reference]);
   error_log('Encontro: pagamento aprovado em reserva cancelada com período já ocupado; reembolso manual necessário para a reserva '.$reference);
   respond(['received'=>true]);
  }
  if($next!==null){$q=$pdo->prepare('UPDATE reservations SET status=?,payment_id=? WHERE id=?');$q->execute([$next,$id,$reference]);}
  respond(['received'=>true]);
 }
 if(!in_array($action,['reservations','reserve','profile','my-spaces','save-space','host-reservations','chat-access','cancel-reservation'],true))respond(['error'=>'Rota não encontrada.'],404);
 if((in_array($action,['my-spaces','host-reservations'],true)&&$method!=='GET')||(in_array($action,['save-space','chat-access','cancel-reservation'],true)&&$method!=='POST'))respond(['error'=>'Método não permitido.'],405);
 if(($action==='reserve'&&$method!=='POST')||($action==='reservations'&&$method!=='GET')||($action==='profile'&&!in_array($method,['GET','POST'],true)))respond(['error'=>'Método não permitido.'],405);
 $header=$_SERVER['HTTP_AUTHORIZATION']??'';if(!preg_match('/^Bearer (.+)$/',$header,$match))respond(['error'=>'Entre na sua conta.'],401);
 try{$token=firebase()->createAuth()->verifyIdToken($match[1],true);}catch(Throwable $e){respond(['error'=>'Sessão inválida. Entre novamente.'],401);}
 $uid=$token->claims()->get('sub');$email=$token->claims()->get('email','');$pdo=database();
 $q=$pdo->prepare('INSERT INTO users(firebase_uid,email) VALUES (?,?) ON DUPLICATE KEY UPDATE email=VALUES(email)');$q->execute([$uid,$email]);
 $q=$pdo->prepare('SELECT id FROM users WHERE firebase_uid=?');$q->execute([$uid]);$userId=$q->fetchColumn();
 if($action==='my-spaces'){$q=$pdo->prepare('SELECT * FROM spaces WHERE owner_id=? ORDER BY id DESC');$q->execute([$userId]);respond(array_map('publicSpace',$q->fetchAll(PDO::FETCH_ASSOC)));}
 if($action==='host-reservations'){$q=$pdo->prepare('SELECT r.id,r.check_in,r.check_out,r.plan,r.billable_days,r.total,r.status,r.cancelled_by,r.contact_name,r.guests,r.phone,r.message,s.name FROM reservations r JOIN spaces s ON s.id=r.space_id WHERE s.owner_id=? ORDER BY r.created_at DESC');$q->execute([$userId]);respond($q->fetchAll(PDO::FETCH_ASSOC));}
 if($action==='save-space'){
  if((int)($_SERVER['CONTENT_LENGTH']??0)>40000)respond(['error'=>'Solicitação muito grande.'],413);
  $input=json_decode(file_get_contents('php://input'),true,512,JSON_THROW_ON_ERROR);if(!is_array($input))respond(['error'=>'Dados inválidos.'],400);
  try{$data=validateSpace($input);}catch(InvalidArgumentException $e){respond(['error'=>$e->getMessage()],422);}
  $id=$input['id']??null;$pdo->beginTransaction();
  if($id!==null){
   if(!filter_var($id,FILTER_VALIDATE_INT)||$id<1){$pdo->rollBack();respond(['error'=>'Espaço inválido.'],422);}
   $q=$pdo->prepare('SELECT id FROM spaces WHERE id=? AND owner_id=? FOR UPDATE');$q->execute([$id,$userId]);
   if(!$q->fetchColumn()){$pdo->rollBack();respond(['error'=>'Espaço não encontrado para esta conta.'],404);}
   $sets=implode(',',array_map(fn($key)=>$key.'=?',array_keys($data)));$q=$pdo->prepare('UPDATE spaces SET '.$sets.' WHERE id=? AND owner_id=?');$q->execute([...array_values($data),$id,$userId]);
  }else{
   $data['owner_id']=$userId;$data['is_demo']=0;$columns=implode(',',array_keys($data));$marks=implode(',',array_fill(0,count($data),'?'));
   $q=$pdo->prepare('INSERT INTO spaces ('.$columns.') VALUES ('.$marks.')');$q->execute(array_values($data));$id=(int)$pdo->lastInsertId();
  }
  $pdo->commit();$q=$pdo->prepare('SELECT * FROM spaces WHERE id=? AND owner_id=?');$q->execute([$id,$userId]);respond(publicSpace($q->fetch(PDO::FETCH_ASSOC)),201);
 }
 if($action==='reservations'){$q=$pdo->prepare('SELECT r.id,r.event_date,r.check_in,r.check_out,r.plan,r.billable_days,r.total,r.status,r.cancelled_by,s.name FROM reservations r JOIN spaces s ON s.id=r.space_id WHERE r.user_id=? ORDER BY r.created_at DESC');$q->execute([$userId]);respond($q->fetchAll(PDO::FETCH_ASSOC));}
 if($action==='profile'&&$method==='GET'){$q=$pdo->prepare('SELECT name,phone FROM users WHERE id=?');$q->execute([$userId]);respond($q->fetch(PDO::FETCH_ASSOC));}
 if($action==='reserve'){
  $url=rtrim(env('APP_URL'),'/');
  if(!env('MP_ACCESS_TOKEN')||!env('MP_WEBHOOK_SECRET')||!filter_var($url,FILTER_VALIDATE_URL)||parse_url($url,PHP_URL_SCHEME)!=='https'||parse_url($url,PHP_URL_USER)!==null)respond(['error'=>'Pagamentos ainda não configurados.'],503);
 }
 if((int)($_SERVER['CONTENT_LENGTH']??0)>12000)respond(['error'=>'Solicitação muito grande.'],413);
 $input=json_decode(file_get_contents('php://input'),true,512,JSON_THROW_ON_ERROR);
 if(!is_array($input))respond(['error'=>'Dados inválidos.'],400);
 if($action==='profile'){
  try{$data=profileUpdate($input);}catch(InvalidArgumentException $e){respond(['error'=>$e->getMessage()],422);}
  $sets=implode(',',array_map(fn($key)=>$key.'=?',array_keys($data)));
  $q=$pdo->prepare('UPDATE users SET '.$sets.' WHERE id=?');$q->execute([...array_values($data),$userId]);
  $q=$pdo->prepare('SELECT name,phone FROM users WHERE id=?');$q->execute([$userId]);respond($q->fetch(PDO::FETCH_ASSOC));
 }
 if($action==='cancel-reservation'){
  try{
   $result=cancelReservation($pdo,$input['reservation_id']??null,(int)$userId,function(string $preferenceId): void {
    try{expireCheckoutPreference($preferenceId,fn(string $path,array $payload,string $method)=>mp($path,$payload,$method));}
    catch(Throwable $e){error_log('Encontro: falha ao encerrar a preferência '.$preferenceId.' — '.get_class($e));throw new ReservationException('Não foi possível encerrar o checkout agora. O período segue reservado; tente novamente em instantes.',503);}
   });
  }catch(ReservationException $e){respond(['error'=>$e->getMessage()],$e->status);}
  respond($result);
 }
 if($action==='chat-access'){
  $reservationId=$input['reservation_id']??null;
  if(!is_string($reservationId)||!preg_match('/^[a-f0-9]{32}$/D',$reservationId))respond(['error'=>'Reserva inválida.'],422);
  $q=$pdo->prepare('SELECT r.id FROM reservations r JOIN spaces s ON s.id=r.space_id WHERE r.id=? AND (r.user_id=? OR s.owner_id=?)');$q->execute([$reservationId,$userId,$userId]);
  if(!$q->fetchColumn())respond(['error'=>'Conversa não encontrada para esta conta.'],404);
  firebase()->createDatabase()->getReference('chats/'.$reservationId.'/members/'.$uid)->set(true);
  respond(['ready'=>true]);
 }
 $contactName=$input['contact_name']??'';
 $phone=$input['phone']??'';
 if(!is_string($contactName)||strlen(trim($contactName))<2||strlen($contactName)>480||mb_strlen($contactName)>120||!is_string($phone)||!validPhone($phone))respond(['error'=>'Informe seu nome e um celular válido com DDD.'],422);
 $guests=filter_var($input['guests']??null,FILTER_VALIDATE_INT);$spaceId=filter_var($input['space_id']??null,FILTER_VALIDATE_INT);
 $message=$input['message']??'';
 if(!$guests||$guests<1||!$spaceId||!is_string($message)||!trim($message)||mb_strlen($message)>2000)respond(['error'=>'Confira os dados do evento.'],422);
 $pdo->beginTransaction();$q=$pdo->prepare('SELECT * FROM spaces WHERE id=? FOR UPDATE');$q->execute([$spaceId]);$space=$q->fetch(PDO::FETCH_ASSOC);
 if(!$space||!$space['active']||!empty($space['is_demo'])||$guests>$space['capacity']){$pdo->rollBack();respond(['error'=>'Espaço indisponível ou capacidade inválida.'],422);}
 $plan=$input['plan']??'daily';
 try{$quote=bookingQuote($input['check_in']??null,$input['check_out']??null,$plan,(string)$space['daily_price'],$space['weekend_price']===null?null:(string)$space['weekend_price']);enforceSpaceSchedule($space,$quote);}
 catch(InvalidArgumentException $e){$pdo->rollBack();respond(['error'=>$e->getMessage()],422);}
 $blockedUntil=(new DateTimeImmutable($quote['check_out'],new DateTimeZone('America/Sao_Paulo')))->modify('+'.(int)$space['cleanup_minutes'].' minutes')->format('Y-m-d H:i:s');
 $q=$pdo->prepare("SELECT id FROM reservations WHERE space_id=? AND check_in < ? AND blocked_until > ? AND status IN ('creating','pending','approved') LIMIT 1");$q->execute([$spaceId,$blockedUntil,$quote['check_in']]);
 if($q->fetchColumn()){$pdo->rollBack();respond(['error'=>'Há uma solicitação ativa em parte deste período. Escolha outra entrada ou saída, ou contate o atendimento.'],409);}
 $id=bin2hex(random_bytes(16));$q=$pdo->prepare('INSERT INTO reservations(id,user_id,space_id,event_date,check_in,check_out,blocked_until,plan,billable_days,contact_name,guests,phone,message,total) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)');$q->execute([$id,$userId,$spaceId,$quote['event_date'],$quote['check_in'],$quote['check_out'],$blockedUntil,$plan,$quote['days'],trim($contactName),$guests,$phone,trim($message),$quote['total']]);
 $q=$pdo->prepare('UPDATE users SET name=?,phone=? WHERE id=?');$q->execute([trim($contactName),$phone,$userId]);$pdo->commit();
 try {
  firebase()->createDatabase()->getReference('chats/'.$id.'/members/'.$uid)->set(true);
  if($space['owner_id']){$q=$pdo->prepare('SELECT firebase_uid FROM users WHERE id=?');$q->execute([$space['owner_id']]);$ownerUid=$q->fetchColumn();if($ownerUid)firebase()->createDatabase()->getReference('chats/'.$id.'/members/'.$ownerUid)->set(true);}
 }catch(Throwable $e){error_log('Encontro: chat pendente de configuração para a reserva '.$id);}
 try {
  $checkout=startReservationCheckout(fn()=>mp('/checkout/preferences',['items'=>[['id'=>(string)$spaceId,'title'=>$space['name'].' — '.$quote['check_in'].' a '.$quote['check_out'].' ('.$quote['days'].' diárias)','quantity'=>1,'currency_id'=>'BRL','unit_price'=>(float)$quote['total']]],'external_reference'=>$id,'payer'=>['email'=>$email],'notification_url'=>$url.'/api.php?action=webhook','back_urls'=>['success'=>$url.'/?payment=success','pending'=>$url.'/?payment=pending','failure'=>$url.'/?payment=failure'],'auto_return'=>'approved']),fn(string $preferenceId)=>saveReservationPreference($pdo,$id,$preferenceId),env('MP_SANDBOX','true')==='true');
  respond(['reservation_id'=>$id,...$checkout],201);
 }catch(Throwable $e){
  error_log('Encontro: checkout requer conciliação para a reserva '.$id);
  respond(['error'=>'Não foi possível confirmar o checkout. O período foi mantido reservado para conferência. Consulte Minhas reservas antes de tentar novamente.','reservation_id'=>$id],503);
 }
}catch(JsonException $e){respond(['error'=>'Dados inválidos.'],400);}catch(PDOException $e){if(isset($pdo)&&$pdo->inTransaction())$pdo->rollBack();$info=$e->errorInfo;$driverCode=is_array($info)&&isset($info[1])?(string)$info[1]:'n/a';$message=preg_replace('/((?:password|passwd|pwd)\\s*[=:]\\s*)[^;\\s]*/i','$1[redacted]',$e->getMessage())??'diagnostic unavailable';error_log('Encontro API: PDOException SQLSTATE='.$e->getCode().' driver='.$driverCode.' message='.$message);respond(['error'=>'Serviço temporariamente indisponível. Verifique a configuração ou tente novamente.'],503);}catch(Throwable $e){if(isset($pdo)&&$pdo->inTransaction())$pdo->rollBack();error_log('Encontro API: '.get_class($e));respond(['error'=>'Serviço temporariamente indisponível. Verifique a configuração ou tente novamente.'],503);}
