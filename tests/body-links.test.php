<?php
// 본문의 [이름](주소)·'- ' 목록 출력. 저장된 본문은 그대로 두고 renderPlainText()가 화면에서만 바꾼다
require __DIR__.'/../includes/ContentPresenter.php';
$failures=0;
function check(string $name,bool $ok,string $got=''): void {global $failures;if(!$ok){$failures++;fwrite(STDERR,"FAIL $name".($got!==''?": $got":'')."\n");}}
function same(string $name,string $body,string $want): void {$got=renderPlainText($body);check($name,$got===$want,$got);}
function ext(string $href,string $label): string {return '<a href="'.$href.'" target="_blank" rel="noopener noreferrer">'.$label.'<span class="sr-only"> (새 탭)</span></a>';}
function anchors(string $html): array {
    $dom=new DOMDocument();libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="UTF-8"><div>'.$html.'</div>');
    $out=[];foreach($dom->getElementsByTagName('a') as $a)$out[]=$a;return $out;
}
// 고치기 전 출력 방식: 링크·목록 문법이 없는 글은 이것과 바이트까지 같아야 한다
function oldRender(string $text): string {
    $p=preg_split('/(?:\r\n|\r|\n){2,}/',trim(htmlspecialchars($text,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')));
    return !$p||$p===['']?'':implode("\n",array_map(static fn($x)=>'<p>'.nl2br(linkSiteAddresses($x),false).'</p>',$p));
}

// 링크
same('한 개','[이름](https://a.example/x)','<p>'.ext('https://a.example/x','이름').'</p>');
same('문장 중간·여러 개','앞 [가](https://a.example/1) · [나](http://b.example/2) 뒤','<p>앞 '.ext('https://a.example/1','가').' · '.ext('http://b.example/2','나').' 뒤</p>');
same('쿼리·&','[가](https://a.example/?a=1&b=2#c)','<p>'.ext('https://a.example/?a=1&amp;b=2#c','가').'</p>');
same('주소의 괄호','([가](https://a.example/w_(x_(y))_z))','<p>('.ext('https://a.example/w_(x_(y))_z','가').')</p>');
same('한글 주소','[가](https://한글.example/법령/근로기준법?조=제1조)','<p>'.ext('https://한글.example/법령/근로기준법?조=제1조','가').'</p>');
same('이름의 대괄호·괄호','[[속보] 제목(1)](https://a.example)','<p>'.ext('https://a.example','[속보] 제목(1)').'</p>');
same('주소의 @ 경로·포트·대문자','[유튜브](HTTPS://www.example.com:8443/@younglabor-kr)','<p>'.ext('HTTPS://www.example.com:8443/@younglabor-kr','유튜브').'</p>');
same('줄바꿈 유지',"가\n[나](https://a.example/)\n다","<p>가<br>\n".ext('https://a.example/','나')."<br>\n다</p>");
same('앞의 다른 대괄호','[주1] [가](https://a.example/)','<p>[주1] '.ext('https://a.example/','가').'</p>');
same('이 사이트 주소는 같은 창·쿼리 유지','[상담](https://younglabor.kr/services/laborconsult?utm_source=a&utm_medium=b)','<p><a href="https://younglabor.kr/services/laborconsult?utm_source=a&amp;utm_medium=b">상담</a></p>');
same('이름이 이 사이트 주소여도 겹치지 않음','[https://younglabor.kr/a](https://younglabor.kr/a) https://younglabor.kr/b','<p><a href="https://younglabor.kr/a">https://younglabor.kr/a</a> <a href="https://younglabor.kr/b">https://younglabor.kr/b</a></p>');
same('비슷한 도메인은 외부','[가](https://younglabor.kr.evil.example/)','<p>'.ext('https://younglabor.kr.evil.example/','가').'</p>');

// 목록
$ul=static fn(string ...$i)=>"<ul class=\"body-list\">\n<li>".implode("</li>\n<li>",$i)."</li>\n</ul>";
same('줄로 이어진 목록',"제목\n- 가\n- [나](https://a.example/)\n끝","<p>제목</p>\n".$ul('가',ext('https://a.example/','나'))."\n<p>끝</p>");
same('빈 줄로 나뉜 목록',"① 가\n\n- 하나\n\n- 둘\n\n② 나\n\n- 셋","<p>① 가</p>\n".$ul('하나','둘')."\n<p>② 나</p>\n".$ul('셋'));
same('공백만 있는 줄은 목록을 끊지 않음',"- 가\n \n- 나\n- 다",$ul('가','나','다'));
same('CRLF 목록',"- 가\r\n- 나",$ul('가','나'));

// 본문 목록 모양은 전용 클래스에만 건다(다른 화면이 쓰는 .plain-list 등과 겹치면 그 화면 모양이 바뀐다)
$css=file_get_contents(__DIR__.'/../assets/css/style.css');
check('목록 스타일',str_contains($css,'.body-list {') && preg_match_all('/^\.plain-list\b[^{]*\{/m',$css)===2);

// 문법이 없는 글은 그대로
foreach(['','  ','한 줄',"가\n나\n\n다\r\n라","-5도\n-3도","---\n\n---","- - -\n- - -","가 - 나 - 다\n라 - 마","- 하나뿐인 줄","- 청년노동자인권센터 -\n- 편집부 -","—\n– 가\n– 나","* 가\n* 나","[이름]\n(https://a.example/)","[](https://a.example/) [ ](https://a.example/)","https://a.example/ https://younglabor.kr/work. https://younglabor.kr.evil.com/","<b>굵게</b> <a href=\"https://a.example/\">이미 HTML</a>\n<ul><li>가</li></ul>","&amp; &lt;b&gt; 'a' \"b\"","깨진 \xff 글자","조문 [별표 1](개정 2026)"] as $plain) same('불변: '.json_encode($plain,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE),$plain,oldRender($plain));

// 허용하지 않은 주소는 글자로 남는다
foreach(['javascript:alert(1)','JaVaScRiPt:alert(1)',' javascript:alert(1)',"java\tscript:alert(1)","java\nscript:alert(1)","\x01javascript:alert(1)",'&#106;avascript:alert(1)','&#x6A;avascript:alert(1)','javascript&colon;alert(1)','javascript://a.example/%0aalert(1)','data:text/html,<script>alert(1)</script>','data:text/html;base64,PHN2Zz4=','vbscript:x','file:///etc/passwd','ftp://a.example/','//a.example/','/work','https:a.example','https:///a.example','https://','https:// a.example/',"https://a.example/\x00x","https://a.example/\u{200B}x","https://a.example/\u{202E}x","https://a.example/\u{00A0}x",'https://a.example/" onmouseover="alert(1)','https://a.example/"onmouseover=alert(1)','https://a.example/<script>','https://a.example\\@evil.example/','https://user@evil.example/','https://younglabor.kr@evil.example/','https://a.example/ "제목"'] as $bad) {
    $body="[이름]($bad)";same('거부: '.json_encode($bad,JSON_UNESCAPED_UNICODE),$body,oldRender($body));
}
// 공격 입력을 실제 파서로 읽어도 만든 태그·속성만 있다
$attacks=['[<img src=x onerror=alert(1)>](https://a.example/)','["><script>alert(1)</script>](https://a.example/)',"[가](https://a.example/'onmouseover='alert(1))","- <svg onload=alert(1)>\n- [가](https://a.example/?q='><b>)\n- [나](https://a.example/&quot;onclick=alert(1))",'[가](https://a.example/&#34;onclick=alert(1))',"[가](https://younglabor.kr/'onclick='alert(1))",'[a [b](https://a.example/)](https://b.example/)'];
foreach($attacks as $attack) {
    $html=renderPlainText($attack);
    preg_match_all('/<\/?([a-z0-9]+)/i',$html,$tags);
    check('태그: '.$attack,array_diff($tags[1],['p','br','a','ul','li','span'])===[],$html);
    foreach(anchors($html) as $a) {
        $names=[];foreach($a->attributes as $attr)$names[]=$attr->name;
        check('속성: '.$attack,array_diff($names,['href','target','rel'])===[] && preg_match('~^https?://~',$a->getAttribute('href'))===1,$html);
        check('겹친 링크: '.$attack,$a->getElementsByTagName('a')->length===0,$html);
    }
}
check('이름의 HTML은 글자로',str_contains(renderPlainText($attacks[0]),'>&lt;img src=x onerror=alert(1)&gt;<span'));
check('주소가 이중 이스케이프되지 않음',anchors(renderPlainText('[가](https://a.example/?a=1&b=\'2\')'))[0]->getAttribute('href')==="https://a.example/?a=1&b='2'");

// 긴 입력에서도 본문이 사라지지 않고 빨리 끝난다
$start=microtime(true);
foreach([str_repeat('[',50000),str_repeat('[a](https://a.example/(',4000),'[가](https://a.example/'.str_repeat('(a',30000),'[가](https://a.example/'.str_repeat('a',60000),str_repeat('[a',30000)] as $long) check('긴 입력 보존',strip_tags(renderPlainText($long))===$long);
$many=renderPlainText(str_repeat('[가](https://a.example/) ',3000));check('많은 링크',substr_count($many,'<a ')===3000);
check('처리 시간',microtime(true)-$start<5);

// 로컬·미리보기에서는 같은 경로의 이 사이트 주소로 간다(조건 안에 두어 위 시험에서는 url()이 없다)
if(true){function url($path=''){return 'http://localhost:8080/younglabor/'.ltrim($path,'/');}}
same('url() 사용','[가](https://younglabor.kr/work?a=1&b=2)','<p><a href="http://localhost:8080/younglabor/work?a=1&amp;b=2">가</a></p>');
same('이 사이트 첫 화면','[가](https://younglabor.kr)','<p><a href="http://localhost:8080/younglabor/">가</a></p>');

if($failures){fwrite(STDERR,"$failures failed\n");exit(1);}
echo "PASS body links\n";
