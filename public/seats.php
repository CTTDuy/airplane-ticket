<?php
require __DIR__ . '/../src/bootstrap.php';

$flight = find_flight(input_id('flight', $_GET)) ?? fail(404, 'Không có chuyến bay này.');
if (!can_book($flight)) { fail(409, 'Chuyến này không còn nhận đặt chỗ. Bạn chọn chuyến khác nhé.'); }
$taken = taken_seats((int) $flight['id']);
$picked = read_seats($_GET['seats'] ?? []) ?? [];

page_top('Chọn ghế');
?>
<main class="wrap">
    <h1>Chọn ghế</h1>
    <form method="get" action="/book.php" id="seat-form" data-max="<?= MAX_SEATS ?>">
        <input type="hidden" name="flight" value="<?= (int) $flight['id'] ?>">
        <section class="panel seat-info">
            <p class="panel-top"><span><?= day_name($flight['departs_at']) ?></span><span class="code"><?= e($flight['code']) ?></span></p>
            <?php show_leg($flight) ?>
            <ul class="legend">
                <li><span class="seat business"></span><span>Thương gia</span><strong><?= money((int) $flight['price_business']) ?></strong></li>
                <li><span class="seat"></span><span>Phổ thông</span><strong><?= money((int) $flight['price_economy']) ?></strong></li>
                <li><span class="seat taken"></span><span>Đã có người</span></li>
            </ul>
        </section>
        <div class="cabin" role="group" aria-label="Sơ đồ ghế">
            <?php for ($row = 1; $row <= ROWS; $row++): ?>
                <div class="cabin-row<?= $row === BUSINESS_ROWS ? ' last-business' : '' ?>">
                    <?php foreach (SEAT_LETTERS as $i => $letter): $seat = $row . $letter; $busy = in_array($seat, $taken, true); $class = seat_class($seat) ?>
                        <?php if ($i === 3): ?><span class="aisle row-no" aria-hidden="true"><?= $row ?></span><?php endif ?>
                        <label class="seat<?= $class === 'business' ? ' business' : '' ?><?= $busy ? ' taken' : '' ?>">
                            <input type="checkbox" name="seats[]" value="<?= $seat ?>" data-price="<?= seat_price($flight, $seat) ?>"
                                aria-label="Ghế <?= $seat ?>, <?= $class === 'business' ? 'thương gia' : 'phổ thông' ?><?= $busy ? ', đã có người' : '' ?>"<?= $busy ? ' disabled' : (in_array($seat, $picked, true) ? ' checked' : '') ?>>
                            <span><?= $letter ?></span>
                        </label>
                    <?php endforeach ?>
                </div>
            <?php endfor ?>
        </div>
        <div class="seat-pay">
            <p class="total" id="seat-total" aria-live="polite">Chọn từ 1 đến <?= MAX_SEATS ?> ghế</p>
            <button class="btn go">Tiếp tục</button>
        </div>
    </form>
</main>
<script src="/assets/seats.js" defer></script>
<?php page_bottom();
