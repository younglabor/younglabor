<?php
// Value: protects=/media/{번호}?format=jpg가 공개된 이미지만 원본 크기 JPEG로 내주고, 사본이 저장돼 있어도 공개 여부 검사를 건너뛰지 않으며,
//        기존 WebP·480·960 응답은 그대로임
// fails_when=초안·비공개 이미지가 JPEG로 열리거나, 크기·형식·ETag·HEAD·304가 어긋나거나, 캐시 실패가 응답 실패로 번지거나, 변환 실패가 200으로 나가는 경우
// no_claim=카페24 GD의 JPEG 저장 지원과 색차 방식, Cloudflare 캐시 규칙, 인스타그램의 실제 수신은 검증하지 않음
require __DIR__.'/../support/renewal.php';
$root=dirname(__DIR__,2);
$name='younglabor_media_jpeg_test';
$dbPort=getenv('TEST_DB_PORT') ?: '33317';
$server=new PDO("mysql:host=127.0.0.1;port=$dbPort;charset=utf8mb4",'root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$server->exec("DROP DATABASE IF EXISTS $name");$server->exec("CREATE DATABASE $name CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$tmp=sys_get_temp_dir().'/media-jpeg-'.getmypid();@mkdir("$tmp/storage",0700,true);
$probe=stream_socket_server('tcp://127.0.0.1:0');$port=(int)substr(strrchr(stream_socket_get_name($probe,false),':'),1);fclose($probe);
file_put_contents("$tmp/router.php",'<?php function loadEnv($path){return false;}'
 .'$_ENV["DB_HOST"]="127.0.0.1";$_ENV["DB_PORT"]='.var_export($dbPort,true).';'
 .'$_ENV["DB_NAME"]='.var_export($name,true).';$_ENV["DB_USERNAME"]="root";$_ENV["DB_PASSWORD"]="";$_ENV["DB_SOCKET"]="";'
 .'$_ENV["CONTENT_STORAGE_PATH"]='.var_export("$tmp/storage",true).';$_ENV["BASE_URL_LOCAL"]="http://127.0.0.1:'.$port.'/younglabor";'
 .'require '.var_export("$root/tests/support/dev-router.php",true).';');
$proc=proc_open([PHP_BINARY,'-S',"127.0.0.1:$port","$tmp/router.php"],[1=>['file','/dev/null','w'],2=>['file',"$tmp/server.log",'w']],$pipes);

function mediaCall(string $path,string $method='GET',array $headers=[]): array {
 global $port;$found=[];
 $c=curl_init("http://127.0.0.1:$port/younglabor/media/$path");
 curl_setopt_array($c,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>60,CURLOPT_NOBODY=>$method==='HEAD',CURLOPT_HTTPHEADER=>$headers,CURLOPT_FOLLOWLOCATION=>false,
  CURLOPT_HEADERFUNCTION=>function($c,$line) use(&$found){if(str_contains($line,':')){[$k,$v]=explode(':',$line,2);$found[strtolower($k)]=trim($v);}return strlen($line);}]);
 $body=curl_exec($c);
 return ['code'=>curl_getinfo($c,CURLINFO_RESPONSE_CODE),'body'=>(string)$body,'headers'=>$found];
}
/** 막힌 응답은 기존 /media/{번호}와 상태·본문·형식이 같아야 한다 */
function sameBlocked(string $id): bool {
 $webp=mediaCall($id);$jpeg=mediaCall("$id?format=jpg");
 return $webp['code']===404 && $jpeg['code']===404 && $jpeg['body']===$webp['body'] && ($jpeg['headers']['content-type'] ?? '')===($webp['headers']['content-type'] ?? '') && !isset($jpeg['headers']['etag']);
}

try {
 for($i=0;$i<50 && !@fsockopen('127.0.0.1',$port);$i++) usleep(100000);
 putenv("TEST_DB_NAME=$name");$p=renewalTestPdo();
 require_once "$root/includes/RenewalMigration.php";migrateRenewal($p);
 require_once "$root/includes/ContentStorage.php";
 $storage=new ContentStorage("$tmp/storage",static fn(string $from,string $to): bool=>rename($from,$to));
 $p->exec("INSERT INTO content_posts(type,title,slug,summary,body,content_date,status,published_at,author_id) VALUES ('activity','카드','cards','요약','본문','2026-12-30','published',NOW(),1),('activity','초안','draft','요약','본문','2026-12-30','draft',NULL,1)");
 $postId=(int)$p->query("SELECT id FROM content_posts WHERE slug='cards'")->fetchColumn();$draftId=(int)$p->query("SELECT id FROM content_posts WHERE slug='draft'")->fetchColumn();
 $insert=function(int $post,string $purpose,int $order,array $f) use($p): int {
  $p->prepare("INSERT INTO content_files(post_id,purpose,sort_order,storage_name,original_name,mime,byte_size,sha256,width,height,alt_text) VALUES (?,?,?,?,'c.png',?,?,?,?,?,'카드')")
   ->execute([$post,$purpose,$order,$f['storage_name'],$f['mime'],$f['byte_size'],$f['sha256'],$f['width'],$f['height']]);
  return (int)$p->lastInsertId();
 };
 // 왼쪽 절반은 보라, 오른쪽 절반은 투명한 1080x1350 카드
 $card=function(string $purpose) use($storage,$tmp): array {
  $im=imagecreatetruecolor(1080,1350);imagealphablending($im,false);imagesavealpha($im,true);
  imagefilledrectangle($im,0,0,1079,1349,imagecolorallocatealpha($im,0,0,0,127));imagefilledrectangle($im,0,0,539,1349,imagecolorallocate($im,67,0,134));
  imagepng($im,"$tmp/in.png");$up=['error'=>UPLOAD_ERR_OK,'tmp_name'=>"$tmp/in.png",'size'=>filesize("$tmp/in.png"),'name'=>'c.png'];
  return $storage->promote($purpose==='cover'?$storage->stageCover($up,'카드'):$storage->stageGalleryImage($up,'카드'));
 };
 // 저장소에 파일을 직접 넣는다(정상 업로드로는 생기지 않는 상태)
 $plant=function(string $bytes,int $w,int $h) use($tmp): array {
  $n=bin2hex(random_bytes(32));file_put_contents("$tmp/storage/$n",$bytes);
  return ['storage_name'=>$n,'mime'=>'image/webp','byte_size'=>strlen($bytes),'sha256'=>hash('sha256',$bytes),'width'=>$w,'height'=>$h];
 };
 $file=$card('gallery');$id=$insert($postId,'gallery',1,$file);$cover=$card('cover');$coverId=$insert($postId,'cover',0,$cover);
 $draftFile=$card('gallery');$draft=$insert($draftId,'gallery',1,$draftFile);

 // 기존 응답: 저장된 파일 그대로, 헤더 그대로
 $original=function() use($id,$file,$storage): void {
  foreach([''=>$storage->pathFor($file['storage_name']),'?w=480'=>$storage->pathForVariant($file['storage_name'],480),'?w=960'=>$storage->pathForVariant($file['storage_name'],960)] as $query=>$path){
   $r=mediaCall($id.$query);
   check($r['code']===200 && $r['body']===file_get_contents($path) && $r['headers']['etag']==='"'.hash_file('sha256',$path).'"' && $r['headers']['content-type']==='image/webp'
    && $r['headers']['cache-control']==='public, max-age=31536000, immutable' && $r['headers']['content-length']===(string)filesize($path),"WebP response unchanged: $query");
  }
 };
 $original();

 // 공개 이미지: 리다이렉트 없이 200, 원본 크기 JPEG. 첫 요청이 HEAD여도 같다
 $head=mediaCall("$id?format=jpg",'HEAD');
 check(is_file($storage->pathForJpeg($file['storage_name'])),'one JPEG copy cached in private storage');
 $jpeg=mediaCall("$id?format=jpg");$size=getimagesizefromstring($jpeg['body']);
 check($jpeg['code']===200 && $jpeg['headers']['content-type']==='image/jpeg' && $size[0]===1080 && $size[1]===1350 && $size[2]===IMAGETYPE_JPEG,'public image served as full-size JPEG');
 check($jpeg['headers']['content-length']===(string)strlen($jpeg['body']) && strlen($jpeg['body'])<=8*1024*1024 && $jpeg['headers']['x-content-type-options']==='nosniff','length and size limit');
 check($head['code']===200 && $head['body']==='',"HEAD answered without a body");
 foreach(['content-type','content-length','etag','cache-control'] as $h) check($head['headers'][$h]===$jpeg['headers'][$h],"HEAD matches GET: $h");
 $webpEtag=mediaCall((string)$id)['headers']['etag'];check($jpeg['headers']['etag']!==$webpEtag,'JPEG has its own ETag');
 check($jpeg['headers']['cache-control']==='private, no-cache','shared caches may not keep the JPEG');
 $im=imagecreatefromstring($jpeg['body']);$left=imagecolorsforindex($im,imagecolorat($im,200,600));$right=imagecolorsforindex($im,imagecolorat($im,900,600));
 check(min($right['red'],$right['green'],$right['blue'])>=250,'transparent area filled with white');
 check(abs($left['red']-67)<8 && $left['green']<8 && abs($left['blue']-134)<8,'colour kept');
 check(mediaCall("$coverId?format=jpg")['headers']['content-type']==='image/jpeg','cover works too');

 $etag=$jpeg['headers']['etag'];$r=mediaCall("$id?format=jpg",'GET',["If-None-Match: $etag"]);check($r['code']===304 && $r['body']==='' && $r['headers']['etag']===$etag,'304 for the JPEG ETag');
 check(mediaCall("$id?format=jpg",'GET',["If-None-Match: $webpEtag"])['code']===200,'WebP ETag does not match the JPEG');

 // 정해진 값만: 다른 값·빈 값·배열·w 동시 사용은 400
 foreach(['format=png','format=jpeg','format=JPG','format=webp','format=','format','format[]=jpg','format[a]=jpg','format=jpg&w=480','format=jpg&w=960','format=jpg&w=abc','format=jpg&w[]=480'] as $q) {
  $r=mediaCall("$id?$q");check($r['code']===400 && $r['body']==='' && $r['headers']['cache-control']==='no-store',"rejected: $q → {$r['code']}");
 }

 // 사본: 두 번째부터는 저장된 것을 쓴다. 깨진 사본은 다시 만들고, 저장하지 못해도 응답한다
 $cache=$storage->pathForJpeg($file['storage_name']);$inode=fileinode($cache);mediaCall("$id?format=jpg");clearstatcache();
 check(fileinode($cache)===$inode,'cached copy reused');
 file_put_contents($cache,substr($jpeg['body'],0,1000));check(mediaCall("$id?format=jpg")['body']===$jpeg['body'],'damaged copy rebuilt');
 clearstatcache();check(filesize($cache)===strlen($jpeg['body']),'rebuilt copy stored');
 unlink($cache);mkdir($cache,0700);$r=mediaCall("$id?format=jpg");check($r['code']===200 && $r['body']===$jpeg['body'] && $r['headers']['etag']===$etag,'served even when the copy cannot be stored');rmdir($cache);
 mediaCall("$id?format=jpg");clearstatcache();check(is_file($cache),'copy stored again');
 check(array_values(array_filter(scandir("$tmp/storage/.staging"),fn($f)=>$f[0]!=='.' && !str_ends_with($f,'.lock')))===[],'no temporary files left');

 // 공개 여부: 초안·없는 번호·비공개 전환 뒤. 사본이 저장돼 있어도 막힌다
 check($storage->jpegContents($draftFile['storage_name'])!=='' && is_file($storage->pathForJpeg($draftFile['storage_name'])),'draft copy exists for the test');
 check(sameBlocked((string)$draft),'draft blocked even with a stored copy');
 check(sameBlocked('999999') && sameBlocked('0'),'unknown id blocked');
 $p->exec("UPDATE content_posts SET status='draft' WHERE id=$postId");
 check(is_file($cache) && sameBlocked((string)$id) && sameBlocked((string)$coverId),'unpublished post blocked while the copy exists');
 check(mediaCall("$id?format=jpg",'GET',["If-None-Match: $etag"])['code']===404,'no 304 after unpublishing');
 $p->exec("UPDATE content_posts SET status='published' WHERE id=$postId");check(mediaCall("$id?format=jpg")['code']===200,'republished image opens again');

 // 이미 JPEG면 다시 압축하지 않는다
 $src=imagecreatetruecolor(1080,1350);imagefilledrectangle($src,100,100,500,500,0xCEE84F);ob_start();imagejpeg($src,null,91);$raw=ob_get_clean();
 check(mediaCall($insert($postId,'gallery',2,$plant($raw,1080,1350)).'?format=jpg')['body']===$raw,'stored JPEG passed through untouched');

 // 변환할 수 없으면 분명한 오류: 깨진 원본, 화소 한도 초과
 $big=imagecreatetruecolor(2100,2000);ob_start();imagewebp($big,null,50);$bigWebp=ob_get_clean();
 foreach(['damaged'=>$plant('RIFFxxxxWEBPbroken',1080,1350),'too many pixels'=>$plant($bigWebp,2100,2000)] as $label=>$bad) {
  static $order=3;$r=mediaCall($insert($postId,'gallery',$order++,$bad).'?format=jpg');
  check($r['code']===500 && $r['body']==='' && ($r['headers']['content-type'] ?? '')!=='image/jpeg' && $r['headers']['cache-control']==='no-store' && !is_file($storage->pathForJpeg($bad['storage_name'])),"conversion failure is a 500: $label");
 }

 $original();
 check($storage->remove($file['storage_name']) && !is_file($cache),'deleting the image deletes its JPEG copy');
 check(sameBlocked((string)$id),'missing file blocked');
 echo "PASS media JPEG serves published images only, original responses unchanged\n";
} finally {
 proc_terminate($proc);proc_close($proc);
 $server->exec("DROP DATABASE IF EXISTS $name");
 exec('rm -rf '.escapeshellarg($tmp));
}
