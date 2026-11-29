<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
Dotenv\Dotenv::createImmutable(dirname(__DIR__))->safeLoad();
function env(string $key, string $default=''): string { return $_ENV[$key] ?? getenv($key) ?: $default; }
/**
 * Bancos gerenciados hibernam ou reiniciam: a primeira conexão depois de um
 * período ocioso pode falhar mesmo com a configuração correta, e o visitante
 * via "Serviço temporariamente indisponível". Três tentativas curtas resolvem
 * a maior parte desses casos sem esconder credencial ou banco inexistente.
 */
function database(): PDO {
 static $pdo=null;
 if($pdo instanceof PDO)return $pdo;
 $dsn='mysql:host='.env('DB_HOST','127.0.0.1').';port='.env('DB_PORT','3306').';dbname='.env('DB_NAME','encontro').';charset=utf8mb4';
 $options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_TIMEOUT=>5];
 for($attempt=1;;$attempt++){
  try{return $pdo=new PDO($dsn,env('DB_USER'),env('DB_PASSWORD'),$options);}
  catch(PDOException $error){
   if($attempt>=3)throw $error;
   usleep(250000*$attempt);
  }
 }
}
function firebase(): Kreait\Firebase\Factory { return (new Kreait\Firebase\Factory())->withServiceAccount(env('FIREBASE_CREDENTIALS'))->withDatabaseUri(env('FIREBASE_DATABASE_URL')); }
function respond(mixed $data,int $status=200): never { http_response_code($status);echo json_encode($data,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);exit; }
function mp(string $path,?array $payload=null,string $method='GET'): array {
 $curl=curl_init('https://api.mercadopago.com'.$path);
 curl_setopt_array($curl,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>20,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.env('MP_ACCESS_TOKEN'),'Content-Type: application/json']]);
 if($payload!==null||$method!=='GET')curl_setopt_array($curl,[CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_POSTFIELDS=>json_encode($payload??[],JSON_THROW_ON_ERROR)]);
 $result=curl_exec($curl);$status=curl_getinfo($curl,CURLINFO_HTTP_CODE);curl_close($curl);
 if($result===false||$status<200||$status>=300)throw new RuntimeException('Falha no provedor de pagamento.');
 return json_decode($result,true,512,JSON_THROW_ON_ERROR);
}
