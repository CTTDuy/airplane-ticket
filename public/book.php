<?php
require __DIR__ . '/../src/bootstrap.php';

$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
if ($isPost) { require_post(); }
$from = $isPost ? $_POST : $_GET;

$flight = find_flight(input_id('flight', $from)) ?? fail(404, 'Không có chuyến bay này.');
$id = (int) $flight['id'];
if (!can_book($flight)) { fail(409, 'Chuyến này không còn nhận đặt chỗ. Bạn chọn chuyến khác nhé.'); }

$seats = read_seats($from['seats'] ?? []);
if ($seats === null) { fail(422, 'Có ghế không tồn tại trên máy bay này.'); }
if (!$seats || count($seats) > MAX_SEATS) {
    flash('Bạn chọn từ 1 đến ' . MAX_SEATS . ' ghế nhé.', 'error');
    redirect("/seats.php?flight=$id&" . http_build_query(['seats' => $seats]));
}
// Bấm "Đặt vé" hai lần hoặc quay lại sau khi đặt: vé đã có rồi thì mở vé đó.
if ($mine = my_booking_of($id, $seats)) { redirect('/ticket.php?code=' . $mine['code']); }

$back = "/seats.php?flight=$id&" . http_build_query(['seats' => array_values(array_diff($seats, taken_seats($id)))]);
$errors = [];
$status = 200;
$names = array_fill_keys($seats, '');
$contact = ['name' => '', 'phone' => '', 'email' => ''];

if ($isPost) {
    $given = is_array($_POST['passenger'] ?? null) ? $_POST['passenger'] : [];
    foreach ($seats as $seat) {
        $names[$seat] = input($seat, $given);
        if ($names[$seat] === '' || mb_strlen($names[$seat]) > 80) { $errors[] = "Bạn điền tên người ngồi ghế $seat nhé (tối đa 80 chữ)."; }
    }
    $contact = ['name' => input('contact_name'), 'phone' => input('phone'), 'email' => input('email')];
    if ($contact['name'] === '' || mb_strlen($contact['name']) > 80) { $errors[] = 'Bạn điền tên người liên hệ nhé (tối đa 80 chữ).'; }
    $digits = strlen(digits($contact['phone']));
    if (!preg_match('/^\+?[0-9 .-]{8,20}$/', $contact['phone']) || $digits < 8 || strlen($contact['phone']) > 20) { $errors[] = 'Số điện thoại chưa đúng.'; }
    if ($contact['email'] !== '' && (strlen($contact['email']) > 120 || !filter_var($contact['email'], FILTER_VALIDATE_EMAIL))) { $errors[] = 'Email chưa đúng.'; }

    if ($errors) {
        $status = 422;
    } else {
        try {
            $code = book_seats($id, $names, ['phone' => phone_number($contact['phone'])] + $contact, (int) input('expected_total'), input('expected_flight'));
            remember_booking($code);
            flash('Đặt vé xong. Bạn ghi lại mã đặt chỗ để xem hoặc hủy vé sau này nhé.');
            redirect('/ticket.php?code=' . $code);
        } catch (BookingConflict $ex) {
            $errors[] = $ex->getMessage();
            $status = 409;
            $flight = find_flight($id) ?? fail(404, 'Không có chuyến bay này.');
            if (!can_book($flight)) { fail(409, $ex->getMessage()); }
        }
    }
}

$gone = array_values(array_intersect($seats, taken_seats($id)));
if ($gone) {
    $status = 409;
    $errors = ['Ghế ' . implode(', ', $gone) . ' vừa có người đặt. Bạn chọn ghế khác nhé.'];
    $back = "/seats.php?flight=$id&" . http_build_query(['seats' => array_values(array_diff($seats, $gone))]);
}

http_response_code($status);
page_top('Thông tin đặt vé');
?>
<main class="wrap">
    <h1>Thông tin đặt vé</h1>
    <div class="split">
    <aside class="panel">
        <p class="panel-top"><span><?= day_name($flight['departs_at']) ?></span><span class="code"><?= e($flight['code']) ?></span></p>
        <?php show_leg($flight) ?>
        <?php if (!$gone): ?>
        <ul class="bill">
            <?php foreach ($seats as $seat): ?><li><span>Ghế <?= $seat ?>, <?= seat_class($seat) === 'business' ? 'thương gia' : 'phổ thông' ?></span><strong><?= money(seat_price($flight, $seat)) ?></strong></li><?php endforeach ?>
        </ul>
        <p class="total"><span>Tổng cộng</span> <strong><?= money(seats_total($flight, $seats)) ?></strong></p>
        <p><a href="<?= e($back) ?>">Đổi ghế</a></p>
        <?php endif ?>
    </aside>
    <div>
    <?php show_errors($errors) ?>
    <?php if ($gone): ?>
        <p><a class="btn" href="<?= e($back) ?>">Chọn lại ghế</a></p>
    <?php else: ?>
    <form class="stack" method="post" action="/book.php">
        <?= csrf_field() ?>
        <input type="hidden" name="flight" value="<?= $id ?>">
        <input type="hidden" name="expected_total" value="<?= seats_total($flight, $seats) ?>">
        <input type="hidden" name="expected_flight" value="<?= flight_mark($flight) ?>">
        <h2>Hành khách</h2>
        <?php foreach ($seats as $seat): ?>
            <input type="hidden" name="seats[]" value="<?= $seat ?>">
            <label>Người ngồi ghế <?= $seat ?>
                <input name="passenger[<?= $seat ?>]" value="<?= e($names[$seat]) ?>" maxlength="80" placeholder="Họ và tên" required></label>
        <?php endforeach ?>
        <h2>Người liên hệ</h2>
        <label>Họ và tên <input name="contact_name" value="<?= e($contact['name']) ?>" maxlength="80" autocomplete="name" required></label>
        <div class="row2">
            <label>Số điện thoại <input name="phone" type="tel" value="<?= e($contact['phone']) ?>" maxlength="20" autocomplete="tel" required></label>
            <label>Email (không bắt buộc) <input name="email" type="email" value="<?= e($contact['email']) ?>" maxlength="120" autocomplete="email"></label>
        </div>
        <p class="note"><?= strtotime($flight['departs_at']) - time() < CANCEL_HOURS * 3600
            ? 'Chuyến này còn chưa tới ' . CANCEL_HOURS . ' tiếng là bay, đặt xong sẽ không hủy được.'
            : 'Bạn có thể hủy vé trước giờ bay ít nhất ' . CANCEL_HOURS . ' tiếng.' ?></p>
        <button class="btn go">Đặt vé, <?= money(seats_total($flight, $seats)) ?></button>
    </form>
    <?php endif ?>
    </div>
    </div>
</main>
<?php page_bottom();
