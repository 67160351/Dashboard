<?php
// login.php — รวม "ล็อกอิน + สมัครสมาชิก" ไว้หน้าเดียว

require __DIR__ . '/config_mysqli.php';
require __DIR__ . '/csrf.php';

// ---------- Helper ----------
function e($s){ return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8'); }

// Flash (ครั้งเดียวหาย)
function flash_get($key){
  if (!isset($_SESSION[$key])) return null;
  $val = $_SESSION[$key];
  unset($_SESSION[$key]);
  return $val;
}
function flash_set($key, $val){ $_SESSION[$key] = $val; }

// เตรียมค่าไว้ให้ฟอร์มกรอกค้าง
$reg = ['username'=>'','email'=>'','full_name'=>''];
$tab = 'login'; // เปิดแท็บเริ่มต้น

// ---------- Handle POST ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

  // ตรวจ CSRF
  if (!csrf_check($_POST['csrf'] ?? '')) {
    flash_set('error', 'คำขอไม่ถูกต้อง (CSRF) กรุณาลองใหม่');
    header('Location: '.$_SERVER['PHP_SELF']); exit;
  }

  $action = $_POST['action'] ?? '';

  try {

    if ($action === 'login') {
      $email = trim($_POST['email'] ?? '');
      $password = $_POST['password'] ?? '';

      if ($email === '' || $password === '') {
        throw new Exception('กรุณากรอกอีเมลและรหัสผ่าน');
      }

      // หา user จากอีเมล
      $stmt = $mysqli->prepare('SELECT id, username, email, full_name, password_hash FROM users WHERE email = ? LIMIT 1');
      $stmt->bind_param('s', $email);
      $stmt->execute();
      $res = $stmt->get_result();
      $user = $res->fetch_assoc();
      $stmt->close();

      if (!$user || !password_verify($password, $user['password_hash'])) {
        throw new Exception('อีเมลหรือรหัสผ่านไม่ถูกต้อง');
      }

      // เซ็ต session (แสดงชื่อเป็น "username" ตามที่คุณต้องการ)
      $_SESSION['user_id']   = (int)$user['id'];
      $_SESSION['user_email']= $user['email'];
      $_SESSION['user_name'] = $user['username'] ?: $user['email'];

      // อัปเดต last_login
      $stmt2 = $mysqli->prepare('UPDATE users SET last_login = NOW() WHERE id = ?');
      $stmt2->bind_param('i', $_SESSION['user_id']);
      $stmt2->execute();
      $stmt2->close();

      header('Location: dashboard.php'); exit;
    }

    if ($action === 'register') {
      $tab = 'register'; // ให้กลับมาเปิดแท็บสมัคร
      $username  = trim($_POST['username'] ?? '');
      $email     = trim($_POST['email'] ?? '');
      $full_name = trim($_POST['full_name'] ?? '');
      $password  = $_POST['password'] ?? '';

      // เก็บค่าไว้เติมกลับ
      $reg = ['username'=>$username,'email'=>$email,'full_name'=>$full_name];

      // ตรวจความถูกต้องพื้นฐาน
      $errors = [];
      if ($username === '' || !preg_match('/^[A-Za-z0-9_.-]{3,30}$/', $username)) {
        $errors[] = 'Username ต้องเป็นตัวอักษร/ตัวเลข/._- ความยาว 3–30 ตัว';
      }
      if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'อีเมลไม่ถูกต้อง';
      }
      if (mb_strlen($password) < 8) {
        $errors[] = 'รหัสผ่านต้องมีอย่างน้อย 8 ตัวอักษร';
      }
      if ($full_name === '') {
        $errors[] = 'กรุณากรอกชื่อ–นามสกุล';
      }

      if ($errors) {
        throw new Exception(implode('<br>', array_map('e', $errors)));
      }

      // ตรวจซ้ำ username/email
      $stmt = $mysqli->prepare('SELECT 1 FROM users WHERE username = ? OR email = ? LIMIT 1');
      $stmt->bind_param('ss', $username, $email);
      $stmt->execute();
      $stmt->store_result();
      if ($stmt->num_rows > 0) {
        $stmt->close();
        throw new Exception('Username/Email นี้ถูกใช้แล้ว');
      }
      $stmt->close();

      // บันทึก
      $hash = password_hash($password, PASSWORD_DEFAULT);
      $stmt = $mysqli->prepare('INSERT INTO users (username, email, password_hash, full_name) VALUES (?,?,?,?)');
      $stmt->bind_param('ssss', $username, $email, $hash, $full_name);
      $stmt->execute();
      $stmt->close();

      // สมัครสำเร็จ -> เด้งกลับแท็บล็อกอิน + แจ้งข้อความ "เขียว"
      flash_set('success', 'สมัครสมาชิกสำเร็จ! เข้าสู่ระบบได้เลย');
      $tab = 'login';
      // รีเซ็ตค่าในฟอร์มสมัคร
      $reg = ['username'=>'','email'=>'','full_name'=>''];
      // รีเฟรชหน้าให้ flash ทำงานและเคลียร์ POST
      header('Location: '.$_SERVER['PHP_SELF']); exit;
    }

  } catch (Throwable $e) {
    flash_set('error', $e->getMessage());
    header('Location: '.$_SERVER['PHP_SELF'].'?tab='.$tab); exit;
  }
}

// รับ flash
$flash_success = flash_get('success');
$flash_error   = flash_get('error');

// อ่าน tab จาก query หากมี
if (isset($_GET['tab']) && in_array($_GET['tab'], ['login','register'], true)) {
  $tab = $_GET['tab'];
}

?>
<!doctype html>
<html lang="th">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>เข้าสู่ระบบ / สมัครสมาชิก</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <style>
    body { min-height: 100vh; display:flex; align-items:center; background:#f5f7fb; }
    .auth-card { max-width: 520px; width: 100%; }
    .brand { font-weight:700; color:#4f46e5; letter-spacing:.2px; }
  </style>
</head>
<body>
  <main class="container d-flex justify-content-center">
    <div class="card shadow-sm auth-card p-3 p-md-4">
      <div class="mb-3 text-center">
        <div class="brand">MyApp</div>
        <div class="text-muted small">เข้าสู่ระบบหรือสมัครสมาชิก</div>
      </div>

      <?php if ($flash_success): ?>
        <div class="alert alert-success py-2"><?= $flash_success ?></div>
      <?php endif; ?>
      <?php if ($flash_error): ?>
        <div class="alert alert-danger py-2"><?= $flash_error ?></div>
      <?php endif; ?>

      <ul class="nav nav-tabs" id="authTabs" role="tablist">
        <li class="nav-item" role="presentation">
          <button class="nav-link <?= $tab==='login'?'active':'' ?>" id="login-tab" data-bs-toggle="tab" data-bs-target="#login-pane" type="button" role="tab">เข้าสู่ระบบ</button>
        </li>
        <li class="nav-item" role="presentation">
          <button class="nav-link <?= $tab==='register'?'active':'' ?>" id="register-tab" data-bs-toggle="tab" data-bs-target="#register-pane" type="button" role="tab">สมัครสมาชิก</button>
        </li>
      </ul>

      <div class="tab-content pt-3">

        <!-- Login -->
        <div class="tab-pane fade <?= $tab==='login'?'show active':'' ?>" id="login-pane" role="tabpanel">
          <form method="post" novalidate>
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="login">

            <div class="mb-3">
              <label class="form-label">อีเมล</label>
              <input class="form-control" type="email" name="email" placeholder="you@example.com" required>
            </div>

            <div class="mb-2">
              <label class="form-label">รหัสผ่าน</label>
              <input class="form-control" type="password" name="password" placeholder="••••••••" required>
            </div>

            <div class="d-grid mt-3">
              <button class="btn btn-primary" type="submit">เข้าสู่ระบบ</button>
            </div>
          </form>
        </div>

        <!-- Register -->
        <div class="tab-pane fade <?= $tab==='register'?'show active':'' ?>" id="register-pane" role="tabpanel">
          <form method="post" novalidate>
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="register">

            <div class="mb-3">
              <label class="form-label">Username</label>
              <input class="form-control" type="text" name="username" value="<?= e($reg['username']) ?>" placeholder="ชื่อผู้ใช้ (3–30 ตัวอักษร)" required>
            </div>

            <div class="mb-3">
              <label class="form-label">อีเมล</label>
              <input class="form-control" type="email" name="email" value="<?= e($reg['email']) ?>" placeholder="you@example.com" required>
            </div>

            <div class="mb-3">
              <label class="form-label">ชื่อ–นามสกุล</label>
              <input class="form-control" type="text" name="full_name" value="<?= e($reg['full_name']) ?>" placeholder="ชื่อ–นามสกุล" required>
            </div>

            <div class="mb-2">
              <label class="form-label">รหัสผ่าน</label>
              <input class="form-control" type="password" name="password" placeholder="อย่างน้อย 8 ตัวอักษร" required>
            </div>

            <div class="d-grid mt-3">
              <button class="btn btn-success" type="submit">สมัครสมาชิก</button>
            </div>
          </form>
        </div>

      </div>

      <p class="text-center text-muted mt-3 mb-0 small">โปรดใช้รหัสผ่านที่คาดเดายาก และเปิด HTTPS ในโปรดักชัน</p>
    </div>
  </main>

  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
  <script>
    // เปิดแท็บตาม query ?tab=...
    (function(){
      const url = new URL(window.location.href);
      const t = url.searchParams.get('tab');
      if (t === 'register') {
        const triggerEl = document.querySelector('#register-tab');
        if (triggerEl) new bootstrap.Tab(triggerEl).show();
      }
    })();
  </script>
</body>
</html>
