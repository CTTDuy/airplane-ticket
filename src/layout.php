<?php
declare(strict_types=1);

function page_top(string $title, string $area = 'guest'): void
{
    header('Content-Type: text/html; charset=utf-8');
    header("Content-Security-Policy: default-src 'self'; frame-ancestors 'none'; form-action 'self'; base-uri 'none'");
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    $links = $area === 'admin' ? admin_links() : guest_links();
    ?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($title) ?> · Airplane Ticket</title>
    <link rel="icon" href="/assets/icon.svg">
    <link rel="stylesheet" href="/assets/style.css?v=<?= filemtime($_SERVER['DOCUMENT_ROOT'] . '/assets/style.css') ?>">
</head>
<body class="area-<?= e($area) ?>">
<header class="site-head">
    <div class="wrap">
        <a class="brand" href="<?= $area === 'admin' ? '/admin/' : '/' ?>"><img src="/assets/icon.svg" alt="" width="28" height="28">Airplane Ticket</a>
        <nav class="site-nav">
            <?php foreach ($links as $href => $label): ?>
                <a href="<?= e($href) ?>"<?= $href === strtok($_SERVER['REQUEST_URI'], '?') ? ' aria-current="page"' : '' ?>><?= e($label) ?></a>
            <?php endforeach ?>
            <?php if ($area === 'admin' && current_admin()): ?>
                <form method="post" action="/admin/logout.php"><?= csrf_field() ?><button class="btn quiet">Đăng xuất</button></form>
            <?php endif ?>
        </nav>
    </div>
</header>
<?php
    if ($f = take_flash()) {
        echo '<div class="wrap"><p class="alert ' . e($f[0]) . '" role="status">' . e($f[1]) . '</p></div>';
    }
}

function guest_links(): array { return ['/' => 'Tìm chuyến', '/ticket.php' => 'Xem vé đã đặt']; }

function admin_links(): array
{
    return current_admin() ? [
        '/admin/' => 'Tổng quan', '/admin/flights.php' => 'Chuyến bay', '/admin/bookings.php' => 'Vé đã đặt', '/' => 'Xem trang khách',
    ] : ['/' => 'Xem trang khách'];
}

function page_bottom(): void
{
    ?>
<footer class="site-foot">
    <div class="wrap">
        <p>Airplane Ticket, bài tập sinh viên năm 2019, viết lại năm 2026. Chuyến bay và giá vé đều là giả.</p>
        <p><a href="/admin/">Quản lý</a></p>
    </div>
</footer>
</body>
</html>
<?php
}

/** Giờ đi, giờ đến và quãng bay ở giữa. Dùng chung cho danh sách chuyến, trang đặt và vé. */
function show_leg(array $f): void
{
    $minutes = intdiv(strtotime($f['arrives_at']) - strtotime($f['departs_at']), 60);
    $long = intdiv($minutes, 60) ? intdiv($minutes, 60) . ' giờ' . ($minutes % 60 ? ' ' . $minutes % 60 : '') : $minutes . ' phút';
    ?>
<div class="leg">
    <p class="leg-end"><strong><?= date('H:i', strtotime($f['departs_at'])) ?></strong><span><?= e(airport($f['origin'])) ?> (<?= e($f['origin']) ?>)</span></p>
    <p class="leg-line"><span><?= $long ?></span></p>
    <p class="leg-end"><strong><?= arrival($f) ?></strong><span><?= e(airport($f['destination'])) ?> (<?= e($f['destination']) ?>)</span></p>
</div>
<?php
}

/** "Hôm nay", "Ngày mai" hoặc thứ, kèm ngày. */
function day_name(string $datetime): string
{
    $day = date('Y-m-d', strtotime($datetime));
    $name = match ($day) {
        date('Y-m-d') => 'Hôm nay',
        date('Y-m-d', strtotime('+1 day')) => 'Ngày mai',
        default => ['Chủ nhật', 'Thứ hai', 'Thứ ba', 'Thứ tư', 'Thứ năm', 'Thứ sáu', 'Thứ bảy'][(int) date('w', strtotime($day))],
    };
    return $name . ', ' . date('d/m/Y', strtotime($day));
}

/** Bản đồ đường bay, vẽ từ các chuyến đang bán. Bấm vào một nơi để xem chuyến đi từ đó. */
function show_route_map(array $routes, string $from, string $to): void
{
    // Kinh độ, vĩ độ của sân bay và phía đặt tên.
    $spots = [
        'HAN' => [105.80, 21.22, 'end'], 'HPH' => [106.72, 20.82, 'start'], 'HUI' => [107.70, 16.40, 'end'], 'DAD' => [108.20, 16.04, 'start'],
        'CXR' => [109.22, 11.99, 'start'], 'DLI' => [108.37, 11.75, 'end'], 'SGN' => [106.66, 10.82, 'start'], 'PQC' => [103.99, 10.17, 'end'],
    ];
    $x = fn (string $c): float => map_x($spots[$c][0]);
    $y = fn (string $c): float => map_y($spots[$c][1]);
    echo '<svg class="route-map" viewBox="-36 0 496 584" role="group" aria-label="Bản đồ đường bay Việt Nam, có quần đảo Hoàng Sa và Trường Sa">'
        . '<path class="land" d="' . VIETNAM_LAND . '"/><path class="isles" d="' . HOANG_SA . TRUONG_SA . '"/>'
        . '<text class="sea" x="' . map_x(112.0) . '" y="' . map_y(15.0) . '" text-anchor="middle">Quần đảo Hoàng Sa</text>'
        . '<text class="sea" x="' . map_x(113.2) . '" y="' . map_y(7.0) . '" text-anchor="middle">Quần đảo Trường Sa</text>';
    $drawn = [];
    foreach ($routes as $r) {
        [$a, $b] = [$r['origin'], $r['destination']];
        if (!isset($spots[$a], $spots[$b])) { continue; }
        $on = ($from !== '' || $to !== '') && ($from === '' || $from === $a) && ($to === '' || $to === $b);
        // Chiều đi và chiều về dùng chung một đường cong cho đỡ rối.
        if ($a > $b) { [$a, $b] = [$b, $a]; }
        $drawn["$a$b"] = ['on' => $on || ($drawn["$a$b"]['on'] ?? false), 'a' => $a, 'b' => $b];
    }
    uasort($drawn, fn ($p, $q) => $p['on'] <=> $q['on']);
    foreach ($drawn as ['on' => $on, 'a' => $a, 'b' => $b]) {
        $cx = ($x($a) + $x($b)) / 2 + ($y($b) - $y($a)) * .14;
        $cy = ($y($a) + $y($b)) / 2 - ($x($b) - $x($a)) * .14;
        printf('<path class="route-line%s" d="M%s %sQ%.1f %.1f %s %s"/>', $on ? ' on' : '', $x($a), $y($a), $cx, $cy, $x($b), $y($b));
    }
    foreach ($spots as $code => [, , $side]) {
        $on = $code === $from || $code === $to;
        $name = e(airport($code));
        echo "<a href=\"/?from=$code\" aria-label=\"Chuyến đi từ $name\"><circle class=\"spot-area\" cx=\"{$x($code)}\" cy=\"{$y($code)}\" r=\"15\"/>"
            . '<circle class="spot' . ($on ? ' on' : '') . "\" cx=\"{$x($code)}\" cy=\"{$y($code)}\" r=\"5\"/>"
            . '<text x="' . ($x($code) + ($side === 'end' ? -13 : 13)) . '" y="' . ($y($code) + 5) . "\" text-anchor=\"$side\">$name</text></a>";
    }
    echo '</svg>';
}

/** Báo lỗi của form, in ngay trên form. */
function show_errors(array $errors): void
{
    foreach ($errors as $m) { echo '<p class="alert error" role="alert">' . e($m) . '</p>'; }
}
