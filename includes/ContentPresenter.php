<?php

/**
 * 저장된 본문(평문)을 화면에 낼 HTML로 바꾼다. 저장된 글은 고치지 않는다.
 * 먼저 전부 이스케이프한 뒤 [이름](https://주소)와 이어진 '- ' 줄만 태그로 만든다.
 * 이 두 문법이 없는 글은 <p>와 <br>만 쓰는 예전 출력 그대로다.
 */
function renderPlainText(string $text): string
{
    $escaped = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $paragraphs = preg_split('/(?:\r\n|\r|\n){2,}/', trim($escaped));
    if (!$paragraphs || $paragraphs === ['']) {
        return '';
    }
    if (!hasPlainTextList($paragraphs)) {
        return implode("\n", array_map('renderPlainParagraph', $paragraphs));
    }

    // 목록 항목은 줄마다, 또는 빈 줄을 사이에 두고 이어질 수 있다. 항목이 아닌 줄이 나오면 목록을 닫는다
    $blocks = [];
    $items = [];
    $lines = [];
    $closeList = static function () use (&$blocks, &$items): void {
        if ($items !== []) {
            $blocks[] = "<ul class=\"body-list\">\n<li>" . implode("</li>\n<li>", $items) . "</li>\n</ul>";
            $items = [];
        }
    };
    $closeParagraph = static function () use (&$blocks, &$lines): void {
        if ($lines !== []) {
            $blocks[] = renderPlainParagraph(implode("\n", $lines));
            $lines = [];
        }
    };
    foreach ($paragraphs as $paragraph) {
        foreach (preg_split('/\r\n|\r|\n/', $paragraph) as $line) {
            $item = plainTextListItem($line);
            if ($item !== null) {
                $closeParagraph();
                $items[] = linkBodyText($item);
            } elseif ($items !== [] && trim($line) === '') {
                continue;  // 공백만 있는 줄은 빈 줄처럼 목록을 끊지 않는다
            } else {
                $closeList();
                $lines[] = $line;
            }
        }
        $closeParagraph();
    }
    $closeList();
    return implode("\n", $blocks);
}

function renderPlainParagraph(string $escaped): string
{
    return '<p>' . nl2br(linkBodyText($escaped), false) . '</p>';
}

/** '- 내용' 줄이면 내용을, 아니면 null. '-5도', '---', '- - -', '- 이름 -'은 항목이 아니다. */
function plainTextListItem(string $line): ?string
{
    if (!preg_match('/^- +([^ ].*)$/s', $line, $m) || preg_match('/^[-–—_*=\s]+$|\s-\s*$/u', $m[1])) {
        return null;
    }
    return $m[1];
}

/** 항목이 두 줄 이상 이어진 곳이 있어야 목록을 쓰는 글로 본다. 그런 글에서는 하나뿐인 항목도 목록으로 낸다. */
function hasPlainTextList(array $paragraphs): bool
{
    $previous = false;
    foreach ($paragraphs as $paragraph) {
        foreach (preg_split('/\r\n|\r|\n/', $paragraph) as $line) {
            if (trim($line) === '') {
                continue;
            }
            $current = plainTextListItem($line) !== null;
            if ($current && $previous) {
                return true;
            }
            $previous = $current;
        }
    }
    return false;
}

/**
 * 이스케이프된 본문 한 토막에서 [이름](http(s)://주소)를 링크로 바꾸고, 나머지 글자는 linkSiteAddresses()에 맡긴다.
 * 주소는 http(s)://호스트로 시작해야 하고 공백·제어문자·따옴표(")·꺾쇠·역슬래시·계정(@)이 든 호스트는 받지 않는다.
 * 맞지 않으면 글자 그대로 남는다. 이름과 주소는 이미 이스케이프돼 있으므로 다시 이스케이프하지 않는다.
 */
function linkBodyText(string $escaped): string
{
    $char = '(?:(?!&quot;|&lt;|&gt;)[^\s\p{C}\p{Z}()\\\\])';  // 주소에 쓸 수 있는 글자
    $pattern = '~\[((?:[^\[\]\r\n]|\[[^\[\]\r\n]*+\])++)\]'  // 이름: [속보]처럼 대괄호 한 겹까지
        . '\((https?://[\p{L}\p{N}][\p{L}\p{N}.\-]*+(?::\d{1,5})?+'
        . '(?:[/?#](?:' . $char . '|\((?:' . $char . '|\(' . $char . '*+\))*+\))*+)?+)\)~iu';  // 짝이 맞는 괄호 두 겹까지
    if (!preg_match_all($pattern, $escaped, $links, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
        return linkSiteAddresses($escaped);
    }
    $html = '';
    $offset = 0;
    foreach ($links as [$whole, $label, $address]) {
        if (trim($label[0]) === '') {
            continue;
        }
        $html .= linkSiteAddresses(substr($escaped, $offset, $whole[1] - $offset)) . bodyLink($label[0], $address[0]);
        $offset = $whole[1] + strlen($whole[0]);
    }
    return $html . linkSiteAddresses(substr($escaped, $offset));
}

/** 이 사이트 주소는 같은 창(로컬·미리보기에서는 같은 경로)으로, 다른 사이트는 새 탭으로 연다. 두 값 모두 이스케이프된 것이어야 한다. */
function bodyLink(string $label, string $address): string
{
    if (preg_match('~^https://younglabor\.kr(?=[/?#]|$)(.*)$~is', $address, $m)) {
        $path = ltrim($m[1], '/');
        $href = function_exists('url') ? htmlspecialchars(url(''), ENT_QUOTES, 'UTF-8') . $path : 'https://younglabor.kr/' . $path;
        return '<a href="' . $href . '">' . $label . '</a>';
    }
    return '<a href="' . $address . '" target="_blank" rel="noopener noreferrer">' . $label . '<span class="sr-only"> (새 탭)</span></a>';
}

/**
 * 본문(이미 이스케이프된 평문)에 적힌 이 사이트 주소(https://younglabor.kr/…)만 링크로 바꾼다.
 * 다른 사이트 주소는 글자 그대로 둔다. 로컬·미리보기에서는 같은 경로의 이 사이트 주소로 연결한다.
 */
function linkSiteAddresses(string $escaped): string
{
    return (string)preg_replace_callback('~https://younglabor\.kr(?![A-Za-z0-9\-]|\.[A-Za-z0-9])(/[A-Za-z0-9/_.\-]*)?~', static function (array $m): string {
        $raw = $m[1] ?? '';
        $trail = substr($raw, strlen(rtrim($raw, '.')));  // 문장 끝 마침표는 링크에서 뺀다
        $path = ltrim(rtrim($raw, '.'), '/');
        $text = 'https://younglabor.kr' . rtrim($raw, '.');
        $href = function_exists('url') ? url($path) : 'https://younglabor.kr/' . $path;
        return '<a href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '">' . $text . '</a>' . $trail;
    }, $escaped);
}

function contentTypeLabel(string $type): string
{
    return [
        'activity' => '활동 소식',
        'press' => '언론보도',
        'resource' => '자료실',
        'article' => '청년과노동', 'notice' => '공지·모집',
    ][$type] ?? $type;
}

function resourceCategoryLabel(string $category): string
{
    return [
        'education' => '교육자료',
        'research' => '연구자료',
        'guide' => '안내자료',
        'other' => '기타',
    ][$category] ?? $category;
}

function externalLinkHost(string $url): string
{
    $host = parse_url($url, PHP_URL_HOST);
    return is_string($host) ? strtolower(rtrim($host, '.')) : '';
}

function contentImageSrcset(array $file): string
{
    $id = (int)($file['file_id'] ?? 0);
    $width = (int)($file['file_width'] ?? 0);
    if ($id < 1 || $width < 1) {
        return '';
    }
    $sources = [];
    foreach ([480, 960] as $variantWidth) {
        if ($variantWidth < $width) {
            $sources[] = url('media/' . $id . '?w=' . $variantWidth) . ' ' . $variantWidth . 'w';
        }
    }
    $sources[] = url('media/' . $id) . ' ' . $width . 'w';
    return implode(', ', $sources);
}

function publicPostPath(array $post): string
{
    $slug=$post['slug'];
    return match($post['type']) {
        'article'=>'youth-labor/'.$slug,
        'notice'=>'board/notice--'.$slug,
        'press'=>'board/press--'.$slug,
        'activity'=>'board/'.$slug,
        'resource'=>'resources/'.$slug,
        default=>throw new InvalidArgumentException('Unknown content type')
    };
}
function editorialCategoryLabel(string $category): string {
    return ['story'=>'당사자 이야기','column'=>'칼럼','policy'=>'정책·제도 제안','notice'=>'공지','recruitment'=>'모집','activity'=>'활동 소식','press'=>'언론 소식'][$category]??$category;
}
