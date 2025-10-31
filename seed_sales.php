<?php
// seed_sales.php — safe version for your schema
// - อ่านสคีมาของ fact_sales.payment_method เพื่อเลือก/ตัดข้อความให้พอดีคอลัมน์
// - เติมข้อมูลภายใน 30 วันล่าสุด
// - ?truncate=1 เพื่อล้างตารางก่อน seed

error_reporting(E_ALL);
ini_set('display_errors','1');

require __DIR__ . '/config_mysqli.php';
if (!($mysqli instanceof mysqli) || !$mysqli->ping()) { die('DB not connected'); }

function pick($arr){ return $arr[array_rand($arr)]; }

// ---------- 0) อ่านสคีมาคอลัมน์ payment_method ----------
$pm_is_enum = false;
$pm_enum_values = [];
$pm_max_len = null;

$sql = "SELECT DATA_TYPE, COLUMN_TYPE, CHARACTER_MAXIMUM_LENGTH
        FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fact_sales' AND COLUMN_NAME = 'payment_method'";
$meta = $mysqli->query($sql);
if ($meta && ($m = $meta->fetch_assoc())) {
  $data_type = strtolower($m['DATA_TYPE'] ?? '');
  $coltype   = $m['COLUMN_TYPE'] ?? '';
  $pm_max_len = $m['CHARACTER_MAXIMUM_LENGTH'] !== null ? (int)$m['CHARACTER_MAXIMUM_LENGTH'] : null;

  if ($data_type === 'enum') {
    $pm_is_enum = true;
    // COLUMN_TYPE ตัวอย่าง: enum('Cash','Card','Mobile','Bank')
    if (preg_match_all("/'((?:[^'\\\\]|\\\\.)*)'/", $coltype, $matches)) {
      foreach ($matches[1] as $v) {
        $pm_enum_values[] = stripcslashes($v);
      }
    }
  }
}
if ($meta) $meta->close();

// candidate labels (ยาว/สั้น)
$candidates_long  = ['Cash','Credit Card','Mobile Pay','Bank Transfer'];
$candidates_short = ['Cash','Card','Mobile','Bank'];

// ฟังก์ชันเลือกค่าที่ “เข้ากับสคีมา”
function choose_payment_label($pm_is_enum, $pm_enum_values, $pm_max_len, $candidates_long, $candidates_short){
  if ($pm_is_enum && $pm_enum_values) {
    // ใช้ค่าที่อยู่ใน ENUM เท่านั้น
    return pick($pm_enum_values);
  }
  // ไม่ใช่ ENUM → ใช้ VARCHAR/CHAR: พยายามใช้คำที่เหมาะกับความยาว
  $pool = $candidates_long;
  if ($pm_max_len !== null) {
    // กรองให้ไม่เกินความยาว
    $pool = array_values(array_filter($candidates_long, fn($s)=>mb_strlen($s) <= $pm_max_len));
    if (!$pool) { // ถ้ายังยาวเกินทั้งหมด ลองชุดสั้น
      $pool = array_values(array_filter($candidates_short, fn($s)=>mb_strlen($s) <= $pm_max_len));
      if (!$pool) {
        // ยังยาวเกิน → ตัดคำแรกให้พอดี
        $s = $candidates_short[0];
        return mb_substr($s, 0, max(1, $pm_max_len));
      }
    }
  }
  return pick($pool);
}

// ---------- 1) โหลด dimension ----------
$products = [];
$res = $mysqli->query("SELECT product_id, unit_price FROM dim_product");
while ($r = $res->fetch_assoc()) {
  $products[] = ['product_id'=>(int)$r['product_id'], 'unit_price'=>(float)$r['unit_price']];
}
$res->close();

$stores = [];
$res = $mysqli->query("SELECT store_id FROM dim_store");
while ($r = $res->fetch_assoc()) { $stores[] = (int)$r['store_id']; }
$res->close();

$customers = [];
$res = $mysqli->query("SELECT customer_id FROM dim_customer");
while ($r = $res->fetch_assoc()) { $customers[] = (int)$r['customer_id']; }
$res->close();

if (!$products || !$stores || !$customers) {
  die("ต้องมี dim_product, dim_store, dim_customer อย่างน้อย 1 แถว");
}

// ---------- 2) truncate (ถ้าขอ) ----------
if (isset($_GET['truncate']) && $_GET['truncate']=='1') {
  $mysqli->query("TRUNCATE TABLE fact_sales");
}

// ---------- 3) ตั้งค่าการสุ่ม ----------
$N = 400; // จำนวนบรรทัดที่จะสร้าง
$now = new DateTime('now');

$sql = "INSERT INTO fact_sales
  (date_key, product_id, store_id, customer_id, quantity,
   gross_amount, discount_amount, net_amount, payment_method,
   hour_of_day, created_at)
  VALUES (?,?,?,?,?,?,?,?,?,?,?)";
$stmt = $mysqli->prepare($sql);

$mysqli->begin_transaction();
try {
  for ($i=0; $i<$N; $i++) {
    $daysAgo = random_int(0, 29);
    $dateObj = (clone $now)->modify("-{$daysAgo} days");
    $hour = random_int(7, 20);
    $minute = random_int(0, 59);
    $second = random_int(0, 59);
    $dateObj->setTime($hour, $minute, $second);

    $created_at = $dateObj->format('Y-m-d H:i:s');
    $date_key   = $dateObj->format('Y-m-d');

    $p = pick($products);
    $store_id = pick($stores);
    $customer_id = pick($customers);

    $qty = random_int(1, 5);
    $gross = $p['unit_price'] * $qty;
    $discRates = [0, 0.05, 0.10, 0.15, 0.20];
    $discount = round($gross * pick($discRates), 2);
    $net = round($gross - $discount, 2);

    $pm = choose_payment_label($pm_is_enum, $pm_enum_values, $pm_max_len, $candidates_long, $candidates_short);

    $stmt->bind_param(
      'siiiidddsis',
      $date_key,
      $p['product_id'],
      $store_id,
      $customer_id,
      $qty,
      $gross,
      $discount,
      $net,
      $pm,
      $hour,
      $created_at
    );
    $stmt->execute();
  }
  $mysqli->commit();
  echo "OK: inserted {$N} rows into fact_sales";
} catch (Throwable $e) {
  $mysqli->rollback();
  http_response_code(500);
  echo "FAILED: ".$e->getMessage();
}
