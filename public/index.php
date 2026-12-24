<?php
require __DIR__ . '/../src/bootstrap.php';

$from = input('from', $_GET);
$to = input('to', $_GET);
$day = input('day', $_GET);
$errors = [];
$where = ["status = 'open'", 'departs_at > NOW()'];
$params = [];

foreach (['origin' => $from, 'destination' => $to] as $column => $code) {
    if ($code === '') { continue; }
    if (!isset(AIRPORTS[$code])) { $errors[] = 'Bạn chọn sân bay trong danh sách nhé.'; continue; }
    $where[] = "$column = ?";
    $params[] = $code;
}
if ($from !== '' && $from === $to) { $errors[] = 'Nơi đi và nơi đến phải khác nhau.'; }
if ($day !== '') {
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $day);
    if (!$d || $d->format('Y-m-d') !== $day) {
        $errors[] = 'Ngày đi chưa đúng.';
        $day = '';
    } else {
        $where[] = 'departs_at >= ? AND departs_at < ? + INTERVAL 1 DAY';
        array_push($params, $day, $day);
    }
}
$flights = $errors ? [] : q('SELECT f.*, (SELECT COUNT(*) FROM tickets t WHERE t.flight_id = f.id AND t.held = 1) AS sold
    FROM flights f WHERE ' . implode(' AND ', $where) . ' ORDER BY departs_at, id LIMIT 30', $params)->fetchAll();
$searched = $from !== '' || $to !== '' || $day !== '';

if ($errors) { http_response_code(422); }
$routes = q("SELECT DISTINCT origin, destination FROM flights WHERE status = 'open' AND departs_at > NOW()")->fetchAll();
page_top('Tìm chuyến bay');
?>
<section class="hero">
    <div class="wrap">
        <div>
            <h1>Bạn muốn bay đâu?</h1>
            <p>Chọn chuyến, tự chọn ghế trên sơ đồ, nhận mã đặt chỗ ngay.</p>
            <form class="search" method="get" action="/">
                <?php foreach (['from' => ['Nơi đi', $from], 'to' => ['Nơi đến', $to]] as $name => [$label, $value]): ?>
                    <label><?= $label ?>
                        <select name="<?= $name ?>">
                            <option value="">Tất cả</option>
                            <?php foreach (AIRPORTS as $code => $city): ?>
                                <option value="<?= $code ?>"<?= $code === $value ? ' selected' : '' ?>><?= e($city) ?> (<?= $code ?>)</option>
                            <?php endforeach ?>
                        </select>
                    </label>
                <?php endforeach ?>
                <label>Ngày đi <input type="date" name="day" value="<?= e($day) ?>" min="<?= date('Y-m-d') ?>"></label>
                <button class="btn go">Tìm chuyến</button>
            </form>
        </div>
        <?php show_route_map($routes, $from, $to) ?>
    </div>
</section>
<main class="wrap">
    <?php show_errors(array_unique($errors)) ?>
    <h2><?= $searched ? 'Chuyến tìm thấy' : 'Chuyến sắp bay' ?></h2>
    <?php if (!$flights && !$errors): ?>
        <p>Không có chuyến nào. Bạn thử ngày khác hoặc <a href="/">xem mọi chuyến</a>.</p>
    <?php endif ?>
    <?php $lastDay = ''; foreach ($flights as $f): $left = ROWS * count(SEAT_LETTERS) - (int) $f['sold'] ?>
        <?php if ($lastDay !== ($d = day_name($f['departs_at']))): $lastDay = $d ?><h3 class="day"><?= $d ?></h3><?php endif ?>
        <article class="flight">
            <?php show_leg($f) ?>
            <p class="flight-info"><span class="code"><?= e($f['code']) ?></span><br>còn <?= $left ?> ghế</p>
            <p class="price"><span>từ</span> <strong><?= money((int) $f['price_economy']) ?></strong></p>
            <?php if ($left > 0): ?><a class="btn quiet" href="/seats.php?flight=<?= (int) $f['id'] ?>" aria-label="Chọn ghế chuyến <?= e($f['code']) ?>">Chọn ghế</a><?php else: ?><span class="status">Hết ghế</span><?php endif ?>
        </article>
    <?php endforeach ?>
    <?php if (count($flights) === 30): ?><p class="note">Đang hiện 30 chuyến gần nhất. Chọn ngày hoặc nơi đi để thu hẹp.</p><?php endif ?>
</main>
<?php page_bottom();
