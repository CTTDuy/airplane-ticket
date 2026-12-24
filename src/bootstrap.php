<?php
declare(strict_types=1);
// Mọi trang đều nạp file này đầu tiên: CSDL, phiên đăng nhập, chống giả mạo form, hàm dùng chung.

session_start();

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $dsn = sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', getenv('DB_HOST') ?: 'localhost', getenv('DB_NAME') ?: 'airticket');
        $pdo = new PDO($dsn, getenv('DB_USER') ?: 'airticket', getenv('DB_PASS') ?: '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $pdo->exec("SET time_zone = '+07:00'");
    }
    return $pdo;
}

/** Chạy câu lệnh có tham số. Không bao giờ ghép dữ liệu người dùng vào $sql. */
function q(string $sql, array $params = []): PDOStatement
{
    $st = db()->prepare($sql);
    $st->execute($params);
    return $st;
}

function e(mixed $v): string { return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function money(int $v): string { return number_format($v, 0, ',', '.') . ' đ'; }
function when(string $datetime): string { return date('H:i, d/m/Y', strtotime($datetime)); }

function redirect(string $to): never { header("Location: $to", true, 303); exit; }

function fail(int $code, string $message): never
{
    http_response_code($code);
    page_top('Có lỗi');
    echo '<main class="wrap narrow"><h1>Không làm được</h1><p>' . e($message) . '</p><p><a href="/">Về trang chủ</a></p></main>';
    page_bottom();
    exit;
}

function flash(string $message, string $kind = 'ok'): void { $_SESSION['flash'] = [$kind, $message]; }
function take_flash(): ?array { $f = $_SESSION['flash'] ?? null; unset($_SESSION['flash']); return $f; }

/** Lấy một ô chữ của form; mảng hoặc thiếu thì coi là rỗng. Bỏ cả dấu cách đặc biệt và chữ vô hình ở hai đầu. */
function input(string $key, ?array $from = null): string
{
    $v = ($from ?? $_POST)[$key] ?? '';
    return is_string($v) ? preg_replace('/^[\s\p{Z}\p{C}]+|[\s\p{Z}\p{C}]+$/u', '', mb_scrub($v, 'UTF-8')) : '';
}

/** Lấy một mã số dương; chữ, số âm hay số quá lớn đều thành 0. */
function input_id(string $key, ?array $from = null): int
{
    return filter_var(input($key, $from), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 4294967295]]) ?: 0;
}

function csrf_token(): string { return $_SESSION['csrf'] ??= bin2hex(random_bytes(32)); }
function csrf_field(): string { return '<input type="hidden" name="csrf" value="' . csrf_token() . '">'; }

/** Trang chỉ nhận POST thì gọi hàm này đầu tiên. */
function require_post(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Allow: POST'); fail(405, 'Trang này không mở trực tiếp được.'); }
    if (!hash_equals(csrf_token(), input('csrf'))) { fail(403, 'Trang mở lâu quá rồi. Bạn quay lại, tải lại trang và điền lại nhé.'); }
}

function login_admin(int $id): void
{
    session_regenerate_id(true);
    $_SESSION['admin_id'] = $id;
    unset($_SESSION['csrf']);
}

function current_admin(): ?array
{
    static $a = false;
    if ($a === false) { $a = isset($_SESSION['admin_id']) ? (q('SELECT * FROM admins WHERE id = ?', [$_SESSION['admin_id']])->fetch() ?: null) : null; }
    return $a;
}

function require_admin(): array { return current_admin() ?? redirect('/admin/login.php'); }

/** So mật khẩu vừa gửi với tài khoản tìm được; không có tài khoản vẫn tính để thời gian trả lời như nhau. */
function password_ok(?array $account): bool
{
    static $dummy = '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi';
    $pass = $_POST['password'] ?? '';
    return is_string($pass) && password_verify($pass, $account['password_hash'] ?? $dummy) && $account !== null;
}

require __DIR__ . '/flights.php';
require __DIR__ . '/vietnam.php';
require __DIR__ . '/layout.php';
