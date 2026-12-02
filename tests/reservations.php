<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/reservations.php';
$count=0;
function check(bool $value,string $label): void {global $count;if(!$value)throw new RuntimeException($label);$count++;}
function rejected(callable $action,int $status,string $label): void {
 global $count;
 try{$action();}catch(ReservationException $e){if($e->status===$status){$count++;return;}throw new RuntimeException($label.' (status '.$e->status.')');}
 throw new RuntimeException($label.' (não rejeitado)');
}
$pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE spaces(id INTEGER PRIMARY KEY,owner_id INTEGER)');
$pdo->exec("CREATE TABLE reservations(id TEXT PRIMARY KEY,user_id INTEGER,space_id INTEGER,check_in TEXT,check_out TEXT,blocked_until TEXT,status TEXT,preference_id TEXT,payment_id TEXT,cancelled_by TEXT,cancelled_at TEXT,total TEXT NOT NULL DEFAULT '100.00')");
$pdo->exec('INSERT INTO spaces VALUES (10,500),(11,501)');
$insert=$pdo->prepare('INSERT INTO reservations (id,user_id,space_id,check_in,check_out,blocked_until,status,preference_id) VALUES (?,?,?,?,?,?,?,?)');
$row=function(string $id,string $key)use($pdo){$q=$pdo->prepare("SELECT $key FROM reservations WHERE id=?");$q->execute([$id]);return $q->fetchColumn();};
$guest=100;$host=500;

$created=str_repeat('a',32);
$insert->execute([$created,$guest,10,'2030-01-04 09:00:00','2030-01-05 09:00:00','2030-01-05 09:00:00','creating',null]);
$expired=[];
rejected(fn()=>cancelReservation($pdo,$created,$guest,function(string $preference)use(&$expired){$expired[]=$preference;}),409,'Cancelamento durante criação do checkout é bloqueado');
check($row($created,'status')==='creating'&&$row($created,'cancelled_by')===null,'Checkout em criação permanece bloqueado');
check($expired===[],'Não tenta expirar preferência ainda inexistente');

$guestPending=str_repeat('9',32);
$insert->execute([$guestPending,$guest,10,'2030-01-14 09:00:00','2030-01-15 09:00:00','2030-01-15 09:00:00','pending','preference-guest']);
$expired=[];
$result=cancelReservation($pdo,$guestPending,$guest,function(string $preference)use(&$expired){$expired[]=$preference;});
check($result['cancelled_by']==='guest'&&$expired===['preference-guest'],'Cliente cancela checkout pendente e encerra a preferência');
check($row($guestPending,'status')==='cancelled','Cancelamento do cliente grava estado encerrado');

$pending=str_repeat('b',32);
$insert->execute([$pending,$guest,10,'2030-02-04 09:00:00','2030-02-05 09:00:00','2030-02-05 09:00:00','pending','preference-1']);
$expired=[];
$result=cancelReservation($pdo,$pending,$host,function(string $preference)use(&$expired){$expired[]=$preference;});
check($result['cancelled_by']==='host'&&$expired===['preference-1'],'Anfitrião recusa e preferência é encerrada');
check($row($pending,'status')==='cancelled','Recusa do anfitrião grava cancelamento');

$failing=str_repeat('c',32);
$insert->execute([$failing,$guest,10,'2030-03-04 09:00:00','2030-03-05 09:00:00','2030-03-05 09:00:00','pending','preference-2']);
try{
 cancelReservation($pdo,$failing,$guest,function(){throw new RuntimeException('provedor indisponível');});
 check(false,'Falha ao encerrar preferência deveria propagar');
}catch(ReservationException){check(false,'Falha do provedor não deveria virar erro de domínio');}
catch(RuntimeException){check(true,'Falha do provedor é propagada');}
check($row($failing,'status')==='pending'&&$row($failing,'cancelled_by')===null,'Falha no provedor mantém o período bloqueado');

$owned=str_repeat('d',32);
$insert->execute([$owned,$guest,10,'2030-04-04 09:00:00','2030-04-05 09:00:00','2030-04-05 09:00:00','creating',null]);
rejected(fn()=>cancelReservation($pdo,$owned,999,fn()=>null),404,'Terceiro sem vínculo é recusado');
rejected(fn()=>cancelReservation($pdo,str_repeat('e',32),$guest,fn()=>null),404,'Reserva inexistente é recusada');
rejected(fn()=>cancelReservation($pdo,'invalida',$guest,fn()=>null),422,'Identificador inválido é recusado');

$approved=str_repeat('f',32);
$insert->execute([$approved,$guest,10,'2030-05-04 09:00:00','2030-05-05 09:00:00','2030-05-05 09:00:00','approved',null]);
rejected(fn()=>cancelReservation($pdo,$approved,$guest,fn()=>null),409,'Pagamento aprovado exige atendimento');
check($row($approved,'status')==='approved','Aprovação permanece após recusa');

$overlap=str_repeat('1',32);
$insert->execute([$overlap,300,10,'2030-05-04 09:00:00','2030-05-05 09:00:00','2030-05-05 09:00:00','creating',null]);
$period=['id'=>$approved,'space_id'=>10,'check_in'=>'2030-05-04 09:00:00','blocked_until'=>'2030-05-05 09:00:00'];
check(reservationPeriodTaken($pdo,$period),'Conflito de período detectado');
$pdo->exec("UPDATE reservations SET status='cancelled' WHERE id='".$overlap."'");
check(!reservationPeriodTaken($pdo,$period),'Período liberado após cancelamento');
$other=['id'=>$approved,'space_id'=>10,'check_in'=>'2030-06-04 09:00:00','blocked_until'=>'2030-06-05 09:00:00'];
check(!reservationPeriodTaken($pdo,$other),'Período livre sem sobreposição');
check(!reservationPeriodTaken($pdo,['id'=>$overlap,'space_id'=>11,'check_in'=>'2030-05-04 09:00:00','blocked_until'=>'2030-05-05 09:00:00']),'Outro espaço não conta como conflito');

// Pagamento aprovado que chega depois da expiração sistêmica não pode
// reabrir uma reserva se outra reserva já ocupou o mesmo período.
$lateFailed=str_repeat('2',32);
$replacement=str_repeat('3',32);
$insert->execute([$lateFailed,$guest,10,'2030-07-04 09:00:00','2030-07-05 09:00:00','2030-07-05 09:00:00','failed',null]);
$insert->execute([$replacement,300,10,'2030-07-04 09:00:00','2030-07-05 09:00:00','2030-07-05 09:00:00','approved',null]);
$latePayment=['id'=>'987654','external_reference'=>$lateFailed,'transaction_amount'=>100.00,'currency_id'=>'BRL','live_mode'=>false,'status'=>'approved'];
$lateResult=reconcileReservationPayment($pdo,$latePayment,'987654',true);
check($lateResult['manual_refund_required']===true,'Pagamento tardio após expiração exige conciliação/reembolso manual');
check($lateResult['status']==='failed'&&$row($lateFailed,'status')==='failed','Reserva expirada permanece failed quando o período já foi ocupado');
check($row($lateFailed,'payment_id')==='987654','Pagamento tardio é registrado para conciliação');

// Sem conflito, um pagamento aprovado tardio pode reabrir a reserva.
$lateFree=str_repeat('4',32);
$insert->execute([$lateFree,$guest,10,'2030-08-04 09:00:00','2030-08-05 09:00:00','2030-08-05 09:00:00','failed',null]);
$freePayment=['id'=>'987655','external_reference'=>$lateFree,'transaction_amount'=>100.00,'currency_id'=>'BRL','live_mode'=>false,'status'=>'approved'];
$freeResult=reconcileReservationPayment($pdo,$freePayment,'987655',true);
check($freeResult['manual_refund_required']===false&&$freeResult['status']==='approved','Pagamento tardio reabre reserva expirada quando o período está livre');
check($row($lateFree,'status')==='approved','Reserva expirada é reaberta no banco quando não há conflito');
echo "$count verificações de cancelamento passaram.\n";
