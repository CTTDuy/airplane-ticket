<?php
require __DIR__ . '/../src/bootstrap.php';

$errors = [];
$code = strtoupper(input('code', $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : $_GET));
$booking = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_post();
    if (input('action') === 'close') { forget_booking($code); redirect('/'); }
    $found = find_booking($code);
    // Sai mã hay sai số đều báo như nhau, để không ai dò được mã nào có thật.
    $phone = digits(phone_number(input('phone')));
    if ($found && $phone !== '' && hash_equals(digits($found['phone']), $phone)) {
        remember_booking($found['code']);
        redirect('/ticket.php?code=' . $found['code']);
    }
    $errors[] = 'Không tìm thấy vé với mã và số điện thoại này.';
    http_response_code(422);
} elseif ($code !== '') {
    $booking = my_booking($code);
}

header('Cache-Control: no-store');
page_top($booking ? 'Vé ' . $booking['code'] : 'Xem vé đã đặt');

if (!$booking): ?>
<main class="wrap narrow">
    <h1>Xem vé đã đặt</h1>
    <?php show_errors($errors) ?>
    <form class="stack" method="post" action="/ticket.php">
        <?= csrf_field() ?>
        <label>Mã đặt chỗ <input name="code" value="<?= e($code) ?>" maxlength="8" autocomplete="off" required></label>
        <label>Số điện thoại lúc đặt <input name="phone" type="tel" maxlength="20" autocomplete="tel" required></label>
        <button class="btn">Xem vé</button>
    </form>
</main>
<?php else:
    $tickets = q('SELECT * FROM tickets WHERE booking_id = ? ORDER BY id', [$booking['id']])->fetchAll(); ?>
<main class="wrap">
    <h1>Vé của bạn</h1>
    <section class="pass">
        <div class="pass-main">
            <p class="panel-top"><span><?= day_name($booking['departs_at']) ?></span><span class="status status-<?= e($booking['status']) ?>"><?= e(BOOKING_STATUS[$booking['status']]) ?></span></p>
            <?php show_leg($booking) ?>
            <div class="table-scroll"><table class="list">
                <thead><tr><th>Ghế</th><th>Hành khách</th><th class="num">Giá</th></tr></thead>
                <tbody>
                <?php foreach ($tickets as $t): ?>
                    <tr><td class="code"><?= e($t['seat']) ?></td><td><?= e($t['passenger_name']) ?></td><td class="num"><?= money((int) $t['price']) ?></td></tr>
                <?php endforeach ?>
                </tbody>
            </table></div>
        </div>
        <div class="pass-stub">
            <p>Mã đặt chỗ<strong class="pass-code"><?= e($booking['code']) ?></strong></p>
            <p>Chuyến<strong><?= e($booking['flight_code']) ?></strong></p>
            <p>Tổng cộng<strong><?= money((int) $booking['total']) ?></strong></p>
        </div>
    </section>
    <div class="pass-actions">
    <?php if (can_cancel($booking)): ?>
        <form method="post" action="/cancel.php">
            <?= csrf_field() ?><input type="hidden" name="code" value="<?= e($booking['code']) ?>">
            <p>Hủy là hủy cả <?= count($tickets) ?> ghế trong lượt đặt này và không lấy lại được.</p>
            <button class="btn danger">Hủy vé</button>
        </form>
    <?php elseif ($booking['status'] === 'booked'): ?>
        <p>Vé chỉ hủy được trước giờ bay ít nhất <?= CANCEL_HOURS ?> tiếng.</p>
    <?php endif ?>
    <form method="post" action="/ticket.php">
        <?= csrf_field() ?><input type="hidden" name="action" value="close"><input type="hidden" name="code" value="<?= e($booking['code']) ?>">
        <p>Dùng máy chung thì đóng vé khi xem xong. Lần sau mở lại bằng mã đặt chỗ và số điện thoại.</p>
        <button class="btn quiet">Đóng vé này</button>
    </form>
    </div>
</main>
<?php endif;
page_bottom();
