<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/users.php';
$count=0;
function check(bool $value,string $label): void {global $count;if(!$value)throw new RuntimeException($label);$count++;}
check(profileUpdate(['name'=>'Ana Souza'])===['name'=>'Ana Souza'],'Nome isolado aceito (login com Google)');
check(profileUpdate(['phone'=>'(16) 99999-9999'])===['phone'=>'(16) 99999-9999'],'Celular isolado aceito');
check(profileUpdate(['name'=>' Ana Souza ','phone'=>'16999999999'])===['name'=>'Ana Souza','phone'=>'16999999999'],'Campos combinados normalizados');
foreach([[],['name'=>'A'],['name'=>str_repeat('a',121)],['name'=>['Ana']],['name'=>42],['phone'=>''],['phone'=>'123'],['phone'=>str_repeat('9',26)],['phone'=>null],['phone'=>['16999999999']]] as $input){
 $rejected=false;try{profileUpdate($input);}catch(InvalidArgumentException){$rejected=true;}
 check($rejected,'Perfil inválido rejeitado: '.json_encode($input));
}
check(validPhone('(16) 99999-9999'),'Celular com máscara');
check(validPhone('5516999999999'),'Celular com DDI');
check(!validPhone('123'),'Celular curto rejeitado');
check(!validPhone(''),'Celular vazio rejeitado');
check(!validPhone('(00) 00000-0000'),'DDD inválido rejeitado');
echo "$count verificações de perfil passaram.\n";
