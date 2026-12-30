<?php
// 저장된 본문의 링크·목록이 실제 화면(/board, /youth-labor, /resources)에서 태그로 나오고 DB 본문은 그대로인지 본다. 전용 _test DB를 만들고 지운다
require __DIR__.'/../support/renewal.php';
$root=dirname(__DIR__,2);$name='younglabor_body_links_test';$dbPort=getenv('TEST_DB_PORT') ?: '33317';
$server=new PDO("mysql:host=127.0.0.1;port=$dbPort;charset=utf8mb4",'root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$server->exec("DROP DATABASE IF EXISTS $name");$server->exec("CREATE DATABASE $name CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$tmp=sys_get_temp_dir().'/body-links-'.getmypid();@mkdir($tmp,0700,true);
$probe=stream_socket_server('tcp://127.0.0.1:0');$port=(int)substr(strrchr(stream_socket_get_name($probe,false),':'),1);fclose($probe);
file_put_contents("$tmp/router.php",'<?php function loadEnv($path){return false;}'
 .'$_ENV["DB_HOST"]="127.0.0.1";$_ENV["DB_PORT"]='.var_export($dbPort,true).';$_ENV["DB_NAME"]='.var_export($name,true).';$_ENV["DB_USERNAME"]="root";$_ENV["DB_PASSWORD"]="";$_ENV["DB_SOCKET"]="";'
 .'$_ENV["BASE_URL_LOCAL"]="http://127.0.0.1:'.$port.'/younglabor";require '.var_export("$root/tests/support/dev-router.php",true).';');
$proc=proc_open([PHP_BINARY,'-S',"127.0.0.1:$port","$tmp/router.php"],[1=>['file','/dev/null','w'],2=>['file',"$tmp/server.log",'w']],$pipes);
$get=function(string $path) use($port): array {$c=curl_init("http://127.0.0.1:$port/younglabor/$path");curl_setopt_array($c,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>20]);$b=(string)curl_exec($c);return [curl_getinfo($c,CURLINFO_RESPONSE_CODE),$b];};
$failed=null;
try {
 for($i=0;$i<50 && !@fsockopen('127.0.0.1',$port);$i++) usleep(100000);
 putenv("TEST_DB_NAME=$name");$p=renewalTestPdo();
 require_once "$root/includes/RenewalMigration.php";migrateRenewal($p);
 $body="① 소식\n\n- 하나 — [가](https://a.example/?a=1&b=2) · [나](https://b.example/x_(y))\n\n- 둘 <script>alert(1)</script> [다](javascript:alert(1))\n\n[상담](https://younglabor.kr/services/laborconsult?utm_source=t)";
 $q=$p->prepare("INSERT INTO content_posts(type,title,slug,summary,body,content_date,status,published_at,author_id,resource_category,external_url) VALUES (?,?,?,?,?,'2026-12-31','published',NOW(),1,?,?)");
 $q->execute(['activity','활동','links-a','요약 하이픈 - 그대로',$body,null,null]);
 $q->execute(['article','글','links-b','요약',$body,null,null]);
 $q->execute(['resource','자료','links-c','안내 [가](https://a.example/)',null,'guide','https://c.example/']);
 $link='<a href="https://a.example/?a=1&amp;b=2" target="_blank" rel="noopener noreferrer">가<span class="sr-only"> (새 탭)</span></a>';
 foreach(['board/links-a','youth-labor/links-b'] as $path) {
  [$code,$html]=$get($path);
  check($code===200,"$path HTTP $code");
  check(str_contains($html,"<ul class=\"body-list\">\n<li>하나 — $link · "),"$path 목록·링크");
  check(str_contains($html,'href="https://b.example/x_(y)"'),"$path 괄호 주소");
  check(str_contains($html,'&lt;script&gt;alert(1)&lt;/script&gt; [다](javascript:alert(1))</li>'),"$path 거부한 주소·HTML은 글자");
  check(str_contains($html,"href=\"http://127.0.0.1:$port/younglabor/services/laborconsult?utm_source=t\">상담</a>"),"$path 이 사이트 링크");
 }
 [$code,$html]=$get('board/links-a');check(str_contains($html,'<meta name="description" content="요약 하이픈 - 그대로">'),'메타 설명');
 [$code,$html]=$get('resources/links-c');check($code===200 && str_contains($html,'<p>안내 <a href="https://a.example/" target="_blank"'),"자료실 HTTP $code");
 check($p->query("SELECT body FROM content_posts WHERE slug='links-a'")->fetchColumn()===$body,'DB 본문 불변');
} catch(Throwable $e) {$failed=$e;}
proc_terminate($proc);proc_close($proc);
if($failed) fwrite(STDERR,substr((string)@file_get_contents("$tmp/server.log"),-1500));
$server->exec("DROP DATABASE IF EXISTS $name");array_map('unlink',glob("$tmp/*"));@rmdir($tmp);
if($failed){fwrite(STDERR,'FAIL '.$failed->getMessage()."\n");exit(1);}
echo "PASS body links pages\n";
