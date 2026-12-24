<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/src/bootstrap.php';

require_admin();
const PER_PAGE = 20;
const MIN_PRICE = 1000;
const MAX_PRICE = 100000000;
const FIELDS = ['code', 'origin', 'destination', 'departs_at', 'arrives_at', 'price_economy', 'price_business'];

/** Đọc ô ngày giờ của form (2026-01-31T07:30). Ngày không có thật thì trả về null. */
function read_time(string $text): ?string
{
    $t = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $text);
    return $t && $t->format('Y-m-d\TH:i') === $text ? $t->format('Y-m-d H:i:s') : null;
}

function price_errors(array $form): array
{
    $errors = [];
    foreach (['price_economy' => 'phổ thông', 'price_business' => 'thương gia'] as $k => $label) {
        if (!preg_match('/^\d{1,9}$/D', $form[$k]) || (int) $form[$k] < MIN_PRICE || (int) $form[$k] > MAX_PRICE) {
            $errors[] = "Giá $label là số nguyên từ " . money(MIN_PRICE) . ' đến ' . money(MAX_PRICE) . '.';
        }
    }
    if (!$errors && (int) $form['price_business'] < (int) $form['price_economy']) { $errors[] = 'Giá thương gia không được thấp hơn giá phổ thông.'; }
    return $errors;
}

function flight_errors(array $form): array
{
    $errors = [];
    if (!preg_match('/^[A-Z0-9]{2,8}$/D', $form['code'])) { $errors[] = 'Mã chuyến gồm 2 đến 8 chữ không dấu hoặc số.'; }
    if (!isset(AIRPORTS[$form['origin']], AIRPORTS[$form['destination']])) {
        $errors[] = 'Bạn chọn nơi đi và nơi đến trong danh sách nhé.';
    } elseif ($form['origin'] === $form['destination']) {
        $errors[] = 'Nơi đi và nơi đến phải khác nhau.';
    }
    $departs = read_time($form['departs_at']);
    $arrives = read_time($form['arrives_at']);
    if (!$departs || !$arrives) {
        $errors[] = 'Giờ cất cánh hoặc giờ hạ cánh chưa đúng.';
    } else {
        if (strtotime($departs) <= time()) { $errors[] = 'Giờ cất cánh phải ở sau lúc này.'; }
        $length = strtotime($arrives) - strtotime($departs);
        if ($length <= 0) { $errors[] = 'Giờ hạ cánh phải sau giờ cất cánh.'; }
        if ($length > 86400) { $errors[] = 'Chuyến bay không dài quá 24 tiếng. Bạn xem lại ngày hạ cánh nhé.'; }
    }
    return array_merge($errors, price_errors($form));
}

/** Đưa một dòng trong CSDL về đúng dạng các ô của form. */
function flight_form(array $flight): array
{
    $form = ['id' => (int) $flight['id']];
    foreach (FIELDS as $k) { $form[$k] = str_ends_with($k, '_at') ? date('Y-m-d\TH:i', strtotime($flight[$k])) : (string) $flight[$k]; }
    return $form;
}

function has_bookings(int $flightId): bool { return (bool) q('SELECT EXISTS (SELECT 1 FROM bookings WHERE flight_id = ?)', [$flightId])->fetchColumn(); }

$filter = ['from' => input('from', $_GET), 'to' => input('to', $_GET), 'day' => input('day', $_GET)];
foreach (['from', 'to'] as $k) { if (!isset(AIRPORTS[$filter[$k]])) { $filter[$k] = ''; } }
if (!read_time($filter['day'] . 'T00:00')) { $filter['day'] = ''; }
$page = input_id('page', $_GET) ?: 1;
$url = fn (array $more = []): string => '/admin/flights.php?' . http_build_query(array_filter($more + $filter + ['page' => $page > 1 ? $page : ''], fn ($v) => $v !== ''));

$errors = [];
$form = null;
$locked = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_post();
    $action = input('action');
    if (!in_array($action, ['add', 'edit', 'open', 'close', 'delete'], true)) { fail(400, 'Yêu cầu không đúng.'); }
    if ($action === 'add' || $action === 'edit') {
        $form = ['id' => 0];
        foreach (FIELDS as $k) { $form[$k] = input($k); }
        $form['code'] = strtoupper($form['code']);
    }
    $done = '';
    $values = fn (array $form): array => [$form['code'], $form['origin'], $form['destination'], read_time($form['departs_at']), read_time($form['arrives_at']), (int) $form['price_economy'], (int) $form['price_business']];
    db()->beginTransaction();
    try {
        if ($action === 'add') {
            $errors = flight_errors($form);
            if (!$errors) {
                q('INSERT INTO flights (code, origin, destination, departs_at, arrives_at, price_economy, price_business) VALUES (?, ?, ?, ?, ?, ?, ?)', $values($form));
                $done = 'Đã thêm chuyến ' . $form['code'] . '.';
            }
        } else {
            // Khóa dòng chuyến bay: không ai đặt được vé giữa lúc kiểm và lúc sửa.
            $flight = q('SELECT * FROM flights WHERE id = ? FOR UPDATE', [input_id('id')])->fetch();
            if (!$flight) { fail(404, 'Không có chuyến bay này.'); }
            $id = (int) $flight['id'];
            if ($action === 'edit') {
                $form['id'] = $id;
                $locked = has_bookings($id);
                if ($locked) {
                    // Khách đã mua theo giờ và tuyến này rồi. Form chỉ gửi giá; ô khác mà gửi lên khác với CSDL thì từ chối.
                    foreach (array_slice(FIELDS, 0, 5) as $k) {
                        $was = flight_form($flight)[$k];
                        if ($form[$k] !== '' && $form[$k] !== $was) { $errors = ['Chuyến này đã có người đặt nên chỉ sửa được giá.']; }
                        $form[$k] = $was;
                    }
                    $errors = array_merge($errors, price_errors($form));
                } else {
                    $errors = flight_errors($form);
                }
                if (!$errors && $locked) {
                    q('UPDATE flights SET price_economy = ?, price_business = ? WHERE id = ?', [(int) $form['price_economy'], (int) $form['price_business'], $id]);
                    $done = 'Đã lưu giá mới của chuyến ' . $form['code'] . '.';
                } elseif (!$errors) {
                    q('UPDATE flights SET code = ?, origin = ?, destination = ?, departs_at = ?, arrives_at = ?, price_economy = ?, price_business = ? WHERE id = ?', [...$values($form), $id]);
                    $done = 'Đã lưu chuyến ' . $form['code'] . '.';
                }
            } elseif ($action === 'delete') {
                if (has_bookings($id)) {
                    flash('Chuyến ' . $flight['code'] . ' đã từng có người đặt nên không xóa được. Bạn có thể ngừng bán.', 'error');
                } else {
                    q('DELETE FROM flights WHERE id = ?', [$id]);
                    $done = 'Đã xóa chuyến ' . $flight['code'] . '.';
                }
            } else {
                q('UPDATE flights SET status = ? WHERE id = ?', [$action === 'open' ? 'open' : 'closed', $id]);
                $done = 'Chuyến ' . $flight['code'] . ($action === 'open' ? ' đã mở bán.' : ' đã ngừng bán. Vé đã đặt vẫn còn hiệu lực.');
            }
        }
        db()->commit();
    } catch (Throwable $ex) {
        if (db()->inTransaction()) { db()->rollBack(); }
        if (!$ex instanceof PDOException || ($ex->errorInfo[1] ?? 0) !== 1062) { throw $ex; }
        $errors = ['Đã có chuyến mang mã này cất cánh đúng giờ đó.'];
    }
    if (!$errors) {
        if ($done !== '') { flash($done); }
        redirect($url());
    }
    http_response_code(422);
} elseif (input('edit', $_GET) !== '') {
    $flight = find_flight(input_id('edit', $_GET)) ?? fail(404, 'Không có chuyến bay này.');
    $form = flight_form($flight);
    $locked = has_bookings($form['id']);
}
$form ??= ['id' => 0] + array_fill_keys(FIELDS, '');
$editing = $form['id'] > 0;

$where = [];
$params = [];
foreach (['from' => 'origin', 'to' => 'destination'] as $k => $column) {
    if ($filter[$k] !== '') { $where[] = "$column = ?"; $params[] = $filter[$k]; }
}
if ($filter['day'] !== '') { $where[] = 'departs_at >= ? AND departs_at < ? + INTERVAL 1 DAY'; array_push($params, $filter['day'], $filter['day']); }
$sqlWhere = $where ? ' WHERE ' . implode(' AND ', $where) : '';
$total = (int) q("SELECT COUNT(*) FROM flights$sqlWhere", $params)->fetchColumn();
$pages = max(1, (int) ceil($total / PER_PAGE));
$page = min($page, $pages);
// Chuyến sắp bay lên trước, gần nhất trên cùng; chuyến đã bay nằm dưới, mới nhất trước.
$flights = q("SELECT f.*, f.departs_at <= NOW() AS gone,
        (SELECT COUNT(*) FROM tickets t WHERE t.flight_id = f.id AND t.held = 1) AS sold,
        EXISTS (SELECT 1 FROM bookings b WHERE b.flight_id = f.id) AS booked
    FROM flights f$sqlWhere ORDER BY gone, ABS(TIMESTAMPDIFF(SECOND, NOW(), f.departs_at)), f.id LIMIT " . PER_PAGE . ' OFFSET ' . ($page - 1) * PER_PAGE, $params)->fetchAll();
$airports = function (string $chosen, string $empty): void {
    echo '<option value="">' . e($empty) . '</option>';
    foreach (AIRPORTS as $code => $city) { echo '<option value="' . e($code) . '"' . ($code === $chosen ? ' selected' : '') . '>' . e("$city ($code)") . '</option>'; }
};
page_top('Chuyến bay', 'admin');
?>
<main class="wrap">
    <h1>Chuyến bay</h1>
    <section class="narrow">
        <?php if ($editing): ?><h2>Sửa chuyến <?= e($locked ? $form['code'] : '') ?></h2><?php else: ?>
        <details<?= $errors ? ' open' : '' ?>><summary class="btn">Thêm chuyến</summary><?php endif ?>
        <?php show_errors($errors) ?>
        <form method="post" action="<?= e($url()) ?>" class="stack">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="<?= $editing ? 'edit' : 'add' ?>">
            <?php if ($editing): ?><input type="hidden" name="id" value="<?= $form['id'] ?>"><?php endif ?>
            <?php if ($locked): ?>
                <p><?= e(airport($form['origin'])) ?> → <?= e(airport($form['destination'])) ?>, cất cánh <?= when($form['departs_at']) ?>.<br>
                    Chuyến này đã có người đặt nên chỉ sửa được giá. Vé đã đặt giữ giá cũ.</p>
            <?php else: ?>
                <label>Mã chuyến <input name="code" required minlength="2" maxlength="8" pattern="[A-Za-z0-9]{2,8}" title="2 đến 8 chữ không dấu hoặc số" value="<?= e($form['code']) ?>"></label>
                <div class="row2">
                    <label>Nơi đi <select name="origin" required><?php $airports($form['origin'], 'Chọn nơi đi') ?></select></label>
                    <label>Nơi đến <select name="destination" required><?php $airports($form['destination'], 'Chọn nơi đến') ?></select></label>
                </div>
                <div class="row2">
                    <label>Cất cánh <input name="departs_at" type="datetime-local" required min="<?= date('Y-m-d\TH:i') ?>" value="<?= e($form['departs_at']) ?>"></label>
                    <label>Hạ cánh <input name="arrives_at" type="datetime-local" required min="<?= date('Y-m-d\TH:i') ?>" value="<?= e($form['arrives_at']) ?>"></label>
                </div>
            <?php endif ?>
            <div class="row2">
                <label>Giá phổ thông (đồng) <input name="price_economy" type="number" required min="<?= MIN_PRICE ?>" max="<?= MAX_PRICE ?>" step="1" value="<?= e($form['price_economy']) ?>"></label>
                <label>Giá thương gia (đồng) <input name="price_business" type="number" required min="<?= MIN_PRICE ?>" max="<?= MAX_PRICE ?>" step="1" value="<?= e($form['price_business']) ?>"></label>
            </div>
            <p><button class="btn"><?= $editing ? 'Lưu' : 'Thêm chuyến' ?></button>
                <?php if ($editing): ?><a class="btn quiet" href="<?= e($url()) ?>">Thôi</a><?php endif ?></p>
        </form>
        <?php if (!$editing): ?></details><?php endif ?>
    </section>

    <h2>Danh sách (<?= $total ?>)</h2>
    <form method="get" action="/admin/flights.php" class="search">
        <label>Nơi đi <select name="from"><?php $airports($filter['from'], 'Tất cả') ?></select></label>
        <label>Nơi đến <select name="to"><?php $airports($filter['to'], 'Tất cả') ?></select></label>
        <label>Ngày bay <input name="day" type="date" value="<?= e($filter['day']) ?>"></label>
        <button class="btn quiet">Lọc</button>
    </form>
    <?php if (!$flights): ?><p>Không có chuyến nào.</p><?php else: ?>
    <div class="table-scroll"><table class="list">
        <thead><tr><th>Chuyến</th><th>Giờ bay</th><th>Giá</th><th>Đã bán</th><th>Bán vé</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($flights as $f): $id = (int) $f['id'] ?>
            <tr<?= $f['gone'] ? ' class="off"' : '' ?>>
                <td><span class="code"><?= e($f['code']) ?></span><br><?= e($f['origin']) ?> → <?= e($f['destination']) ?></td>
                <td class="nowrap"><?= when($f['departs_at']) ?><br>đến <?= when($f['arrives_at']) ?><?= $f['gone'] ? '<br>Đã bay' : '' ?></td>
                <td class="nowrap">Phổ thông <?= money((int) $f['price_economy']) ?><br>Thương gia <?= money((int) $f['price_business']) ?></td>
                <td><a href="/admin/bookings.php?flight=<?= $id ?>"><?= (int) $f['sold'] ?>/<?= count(all_seats()) ?> ghế</a></td>
                <td><span class="status status-<?= e($f['status']) ?>"><?= e(FLIGHT_STATUS[$f['status']]) ?></span></td>
                <td><div class="actions">
                    <a class="btn quiet" href="<?= e($url(['edit' => $id])) ?>" aria-label="Sửa chuyến <?= e($f['code']) ?>">Sửa</a>
                    <form method="post" action="<?= e($url()) ?>"><?= csrf_field() ?>
                        <input type="hidden" name="action" value="<?= $f['status'] === 'open' ? 'close' : 'open' ?>"><input type="hidden" name="id" value="<?= $id ?>">
                        <button class="btn quiet"><?= $f['status'] === 'open' ? 'Ngừng bán' : 'Mở bán' ?></button></form>
                    <?php if (!$f['booked']): ?>
                    <details class="confirm"><summary aria-label="Xóa chuyến <?= e($f['code']) ?>">Xóa</summary>
                        <form method="post" action="<?= e($url()) ?>"><?= csrf_field() ?>
                            <input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= $id ?>">
                            <button class="btn danger">Xóa hẳn chuyến này</button></form></details>
                    <?php endif ?>
                </div></td>
            </tr>
        <?php endforeach ?>
        </tbody>
    </table></div>
    <?php endif ?>
    <?php if ($pages > 1): ?><p class="pages">
        <?php if ($page > 1): ?><a href="<?= e($url(['page' => $page - 1])) ?>">Trang trước</a><?php endif ?>
        Trang <?= $page ?> trên <?= $pages ?>
        <?php if ($page < $pages): ?><a href="<?= e($url(['page' => $page + 1])) ?>">Trang sau</a><?php endif ?>
    </p><?php endif ?>
</main>
<?php page_bottom();
