<?php
/** dashboard.php — Demo-first Dashboard (pretty UI + charts)
 *  - $MODE = 'demo' or 'live'
 *  - demo: สร้างข้อมูลจำลองครบชุด + กราฟ
 *  - live: ดึงจาก fact_sales / dim_* (เหมือนเวอร์ชันก่อนหน้า)
 */

error_reporting(E_ALL);
ini_set('display_errors','0');
ini_set('log_errors','1');
ini_set('error_log', __DIR__.'/php-error.log');

if (session_status() !== PHP_SESSION_ACTIVE) session_start();
if (empty($_SESSION['user_id'])) { header('Location: login.php'); exit; }

$MODE = 'demo'; // ← เปลี่ยนเป็น 'live' เมื่อพร้อมเชื่อม DB จริง

function e($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function nf($n){ return number_format((float)$n, 2); }

$username = $_SESSION['user_name'] ?? $_SESSION['user_email'] ?? 'User';
$DAYS_WINDOW = 30;
$SINCE = (new DateTime("now"))->modify("-{$DAYS_WINDOW} days")->format('Y-m-d 00:00:00');

$kpi = ['sales_30d'=>0,'qty_30d'=>0,'buyers_30d'=>0];
$monthly = [];  // [{ym, net_sales}]
$hourly  = [];  // [{hour_of_day, net_sales}]
$byCat   = [];  // [{category, net_sales}]
$byRegion= [];  // [{region, net_sales}]
$payShare= [];  // [{payment_method, net_sales}]
$topProd = [];  // [{product_name, qty_sold, net_sales}]
$newRet  = ['new_customer_sales'=>0,'returning_sales'=>0];
$banner  = '';

if ($MODE === 'live') {
  // ========= LIVE QUERY MODE =========
  require __DIR__.'/config_mysqli.php';
  try {
    if (!isset($mysqli) || !($mysqli instanceof mysqli) || !$mysqli->ping()) {
      throw new Exception('DB not connected.');
    }

    // KPI
    $sql = "SELECT COALESCE(SUM(net_amount),0) AS s,
                   COALESCE(SUM(quantity),0)   AS q,
                   COALESCE(COUNT(DISTINCT customer_id),0) AS b
            FROM fact_sales WHERE created_at >= ?";
    $stmt=$mysqli->prepare($sql); $stmt->bind_param('s',$SINCE); $stmt->execute();
    $row=$stmt->get_result()->fetch_assoc(); $stmt->close();
    $kpi['sales_30d']=(float)$row['s']; $kpi['qty_30d']=(int)$row['q']; $kpi['buyers_30d']=(int)$row['b'];

    // monthly (6 months)
    $since6 = (new DateTime("first day of -5 month"))->format('Y-m-01 00:00:00');
    $stmt=$mysqli->prepare("SELECT DATE_FORMAT(created_at,'%Y-%m') ym, COALESCE(SUM(net_amount),0) net_sales
                            FROM fact_sales WHERE created_at>=? GROUP BY ym ORDER BY ym");
    $stmt->bind_param('s',$since6); $stmt->execute(); $monthly=$stmt->get_result()->fetch_all(MYSQLI_ASSOC); $stmt->close();

    // hourly
    $stmt=$mysqli->prepare("SELECT hour_of_day, COALESCE(SUM(net_amount),0) net_sales
                            FROM fact_sales WHERE created_at>=? GROUP BY hour_of_day ORDER BY hour_of_day");
    $stmt->bind_param('s',$SINCE); $stmt->execute(); $hourly=$stmt->get_result()->fetch_all(MYSQLI_ASSOC); $stmt->close();

    // by category
    $stmt=$mysqli->prepare("SELECT p.category, COALESCE(SUM(f.net_amount),0) net_sales
                            FROM fact_sales f JOIN dim_product p ON p.product_id=f.product_id
                            WHERE f.created_at>=? GROUP BY p.category ORDER BY net_sales DESC");
    $stmt->bind_param('s',$SINCE); $stmt->execute(); $byCat=$stmt->get_result()->fetch_all(MYSQLI_ASSOC); $stmt->close();

    // by region
    $stmt=$mysqli->prepare("SELECT s.region, COALESCE(SUM(f.net_amount),0) net_sales
                            FROM fact_sales f JOIN dim_store s ON s.store_id=f.store_id
                            WHERE f.created_at>=? GROUP BY s.region ORDER BY net_sales DESC");
    $stmt->bind_param('s',$SINCE); $stmt->execute(); $byRegion=$stmt->get_result()->fetch_all(MYSQLI_ASSOC); $stmt->close();

    // payment
    $stmt=$mysqli->prepare("SELECT payment_method, COALESCE(SUM(net_amount),0) net_sales
                            FROM fact_sales WHERE created_at>=? GROUP BY payment_method ORDER BY net_sales DESC");
    $stmt->bind_param('s',$SINCE); $stmt->execute(); $payShare=$stmt->get_result()->fetch_all(MYSQLI_ASSOC); $stmt->close();

    // top products
    $stmt=$mysqli->prepare("SELECT p.product_name, COALESCE(SUM(f.quantity),0) qty_sold,
                                   COALESCE(SUM(f.net_amount),0) net_sales
                            FROM fact_sales f JOIN dim_product p ON p.product_id=f.product_id
                            WHERE f.created_at>=? GROUP BY p.product_name ORDER BY net_sales DESC LIMIT 10");
    $stmt->bind_param('s',$SINCE); $stmt->execute(); $topProd=$stmt->get_result()->fetch_all(MYSQLI_ASSOC); $stmt->close();

    // new vs returning
    $stmt=$mysqli->prepare("SELECT
             COALESCE(SUM(CASE WHEN c.sign_up_date >= ? THEN f.net_amount ELSE 0 END),0) new_customer_sales,
             COALESCE(SUM(CASE WHEN c.sign_up_date <  ? THEN f.net_amount ELSE 0 END),0) returning_sales
           FROM fact_sales f JOIN dim_customer c ON c.customer_id=f.customer_id
           WHERE f.created_at>=?");
    $stmt->bind_param('sss',$SINCE,$SINCE,$SINCE); $stmt->execute(); $newRet=$stmt->get_result()->fetch_assoc(); $stmt->close();

    if ($kpi['sales_30d']==0 && $kpi['qty_30d']==0 && $kpi['buyers_30d']==0) {
      $banner = "เชื่อมฐานข้อมูลแล้ว แต่ยังไม่มีบันทึกในช่วง {$DAYS_WINDOW} วัน";
    }
  } catch (Throwable $ex) {
    $banner = "LIVE mode error: ".$ex->getMessage()." (แสดง Demo แทน)";
    $MODE = 'demo';
  }
}

if ($MODE === 'demo') {
  // ========= DEMO / SIMULATION MODE =========
  // สร้างข้อมูลจำลองแบบสมจริงพอสำหรับเดโม่
  srand(42);
  // KPI
  $kpi['sales_30d']  = 75842.50;
  $kpi['qty_30d']    = 1245;
  $kpi['buyers_30d'] = 358;

  // 6 เดือนล่าสุด
  $base = [52000, 59000, 61000, 68500, 71340, 75842];
  $ymList = [];
  $d = new DateTime('first day of -5 month');
  for ($i=0; $i<6; $i++) { $ymList[] = $d->format('Y-m'); $d->modify('+1 month'); }
  foreach ($ymList as $i=>$ym) $monthly[] = ['ym'=>$ym,'net_sales'=>$base[$i]];

  // hourly (7–20)
  for ($h=7; $h<=20; $h++) {
    $mult = [7=>0.4, 8=>0.7, 9=>0.8, 10=>1.0, 11=>1.2, 12=>1.1,
             13=>0.9, 14=>0.8, 15=>0.9, 16=>1.1, 17=>1.4, 18=>1.2, 19=>1.0, 20=>0.6];
    $hourly[] = ['hour_of_day'=>$h, 'net_sales'=>round(3000*$mult[$h],2)];
  }

  // category
  $byCat = [
    ['category'=>'Beverage', 'net_sales'=>45305.50],
    ['category'=>'Dessert',  'net_sales'=>22752.75],
    ['category'=>'Food',     'net_sales'=> 7784.25],
  ];

  // region
  $byRegion = [
    ['region'=>'East',    'net_sales'=>28567],
    ['region'=>'Central', 'net_sales'=>25102.5],
    ['region'=>'North',   'net_sales'=>13173],
    ['region'=>'South',   'net_sales'=> 9000],
  ];

  // payment
  $payShare = [
    ['payment_method'=>'Cash',        'net_sales'=>22752.75],
    ['payment_method'=>'Credit Card', 'net_sales'=>15168.60],
    ['payment_method'=>'Mobile Pay',  'net_sales'=>24912.9],
    ['payment_method'=>'Bank',        'net_sales'=> 3792.03],
  ];

  // top products
  $topProd = [
    ['product_name'=>'Iced Americano','qty_sold'=>185,'net_sales'=>8325],
    ['product_name'=>'Thai Tea Latte','qty_sold'=>162,'net_sales'=>8910],
    ['product_name'=>'Cappuccino','qty_sold'=>125,'net_sales'=>5625],
    ['product_name'=>'Green Tea Frappe','qty_sold'=>110,'net_sales'=>6050],
    ['product_name'=>'Blueberry Cheesecake','qty_sold'=>95,'net_sales'=>4900],
    ['product_name'=>'Espresso Shot','qty_sold'=>95,'net_sales'=>2375],
    ['product_name'=>'Strawberry Smoothie','qty_sold'=>88,'net_sales'=>3960],
    ['product_name'=>'Garlic Bread','qty_sold'=>75,'net_sales'=>1875],
    ['product_name'=>'Latte','qty_sold'=>70,'net_sales'=>3150],
    ['product_name'=>'Chocolate Donut','qty_sold'=>63,'net_sales'=>2205],
  ];

  // new vs returning
  $newRet = ['new_customer_sales'=> rand(800,2500), 'returning_sales'=> rand(1500,4000)];
  if (!$banner) $banner = "โหมดสาธิต (Simulated Data) – ยังไม่เชื่อมต่อฐานข้อมูลจริง";
}

?>
<!doctype html>
<html lang="th">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Sales Dashboard</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
  <style>
    body{background:#0f1115;color:#e6e6e6}
    .card{background:#161a22;border:1px solid #1f2633}
    .metric .label{font-size:.9rem;color:#9aa4b2}
    .metric .value{font-size:1.7rem;font-weight:800}
    .muted{color:#9aa4b2}
    .badge-demo{background:#1c2a1f;color:#22e3b0;border:1px solid #285a49}
    .grid-2{display:grid;grid-template-columns:1fr 1fr;gap:12px}
    @media(max-width:992px){.grid-2{grid-template-columns:1fr}}
    canvas{max-height:320px}
    table.table-dark th, table.table-dark td{vertical-align:middle}
    a,a:hover{color:#9aa4b2}
  </style>
</head>
<body>
<div class="container py-4">
  <div class="d-flex justify-content-between align-items-center mb-3">
    <h5 class="m-0">สวัสดี, <?= e($username) ?></h5>
    <div class="d-flex align-items-center gap-2">
      <?php if ($banner): ?><span class="badge badge-demo px-2 py-1"><?= e($banner) ?></span><?php endif; ?>
      <a href="logout.php">ออกจากระบบ</a>
    </div>
  </div>

  <h2 class="mb-3">Sales Dashboard</h2>

  <!-- KPI -->
  <div class="row g-3">
    <div class="col-12 col-lg-4"><div class="card p-3 metric"><div class="label">ยอดขาย <?= e($DAYS_WINDOW) ?> วัน</div><div class="value">฿ <?= e(nf($kpi['sales_30d'])) ?></div></div></div>
    <div class="col-12 col-lg-4"><div class="card p-3 metric"><div class="label">จำนวนชิ้นที่ขาย</div><div class="value"><?= e(number_format($kpi['qty_30d'])) ?></div></div></div>
    <div class="col-12 col-lg-4"><div class="card p-3 metric"><div class="label">จำนวนผู้ซื้อ</div><div class="value"><?= e(number_format($kpi['buyers_30d'])) ?></div></div></div>
  </div>

  <!-- Charts row 1 -->
  <div class="grid-2 mt-3">
    <div class="card p-3">
      <div class="fw-semibold mb-2">ยอดขายรายเดือน (6 เดือนล่าสุด)</div>
      <canvas id="chartMonthly"></canvas>
    </div>
    <div class="card p-3">
      <div class="fw-semibold mb-2">ยอดขายตามชั่วโมง (30 วัน)</div>
      <canvas id="chartHourly"></canvas>
    </div>
  </div>

  <!-- Charts row 2 -->
  <div class="grid-2 mt-3">
    <div class="card p-3">
      <div class="fw-semibold mb-2">ยอดขายตามหมวด (30 วัน)</div>
      <canvas id="chartCat"></canvas>
    </div>
    <div class="card p-3">
      <div class="fw-semibold mb-2">ยอดขายตามภูมิภาค (30 วัน)</div>
      <canvas id="chartRegion"></canvas>
    </div>
  </div>

  <!-- Charts row 3 -->
  <div class="grid-2 mt-3">
    <div class="card p-3">
      <div class="fw-semibold mb-2">สัดส่วนวิธีชำระเงิน (30 วัน)</div>
      <canvas id="chartPay"></canvas>
    </div>
    <div class="card p-3">
      <div class="fw-semibold mb-2">ลูกค้าใหม่ vs ลูกค้าเดิม (30 วัน)</div>
      <canvas id="chartNR"></canvas>
    </div>
  </div>

  <!-- Top products -->
  <div class="card p-3 mt-3">
    <div class="fw-semibold mb-2">Top 10 สินค้า (30 วัน)</div>
    <table class="table table-dark table-sm mb-0">
      <thead><tr><th>สินค้า</th><th class="text-end">ชิ้น</th><th class="text-end">ยอดขาย (฿)</th></tr></thead>
      <tbody>
      <?php foreach($topProd as $t): ?>
        <tr>
          <td><?= e($t['product_name']) ?></td>
          <td class="text-end"><?= e(number_format($t['qty_sold'])) ?></td>
          <td class="text-end"><?= e(nf($t['net_sales'])) ?></td>
        </tr>
      <?php endforeach; if(!$topProd): ?>
        <tr><td colspan="3" class="text-center text-muted">ไม่มีข้อมูล</td></tr>
      <?php endif; ?>
      </tbody>
    </table>
  </div>

  <div class="mt-3 muted" style="font-size:.9rem">
    โหมดปัจจุบัน: <b><?= e(strtoupper($MODE)) ?></b> · ระยะเวลา <?= e($DAYS_WINDOW) ?> วันหลังสุด
  </div>
</div>

<script>
// ---- PHP → JS datasets ----
const monthly = <?= json_encode($monthly, JSON_UNESCAPED_UNICODE) ?>;
const hourly  = <?= json_encode($hourly,  JSON_UNESCAPED_UNICODE) ?>;
const byCat   = <?= json_encode($byCat,   JSON_UNESCAPED_UNICODE) ?>;
const byRegion= <?= json_encode($byRegion,JSON_UNESCAPED_UNICODE) ?>;
const payShare= <?= json_encode($payShare,JSON_UNESCAPED_UNICODE) ?>;
const newRet  = <?= json_encode($newRet,  JSON_UNESCAPED_UNICODE) ?>;

function money(x){ return Number(x||0).toFixed(2); }

// Monthly
new Chart(document.getElementById('chartMonthly'), {
  type: 'bar',
  data: {
    labels: monthly.map(m=>m.ym),
    datasets: [{ label: 'ยอดขาย (฿)', data: monthly.map(m=>m.net_sales) }]
  },
  options: { responsive:true, plugins:{legend:{display:false}}, scales:{y:{ticks:{callback:v=>'฿ '+v.toLocaleString()}}} }
});

// Hourly
new Chart(document.getElementById('chartHourly'), {
  type: 'line',
  data: {
    labels: hourly.map(h=>h.hour_of_day),
    datasets: [{ label: 'ยอดขาย (฿)', data: hourly.map(h=>h.net_sales), tension:.3 }]
  },
  options: { responsive:true, plugins:{legend:{display:false}}, scales:{y:{ticks:{callback:v=>'฿ '+v.toLocaleString()}}} }
});

// Category
new Chart(document.getElementById('chartCat'), {
  type: 'pie',
  data: { labels: byCat.map(c=>c.category||'ไม่ระบุ'), datasets:[{ data: byCat.map(c=>c.net_sales) }] },
  options: { responsive:true }
});

// Region
new Chart(document.getElementById('chartRegion'), {
  type: 'bar',
  data: { labels: byRegion.map(r=>r.region||'ไม่ระบุ'), datasets:[{ label:'ยอดขาย (฿)', data: byRegion.map(r=>r.net_sales) }] },
  options: { responsive:true, plugins:{legend:{display:false}}, scales:{y:{ticks:{callback:v=>'฿ '+v.toLocaleString()}}} }
});

// Payment
new Chart(document.getElementById('chartPay'), {
  type: 'doughnut',
  data: { labels: payShare.map(p=>p.payment_method||'ไม่ระบุ'), datasets:[{ data: payShare.map(p=>p.net_sales) }] },
  options: { responsive:true }
});

// New vs Returning
new Chart(document.getElementById('chartNR'), {
  type: 'bar',
  data: {
    labels: ['30 วันล่าสุด'],
    datasets: [
      { label:'ลูกค้าใหม่', data:[newRet.new_customer_sales||0] },
      { label:'ลูกค้าเดิม', data:[newRet.returning_sales||0] }
    ]
  },
  options: { responsive:true, scales:{y:{ticks:{callback:v=>'฿ '+v.toLocaleString()}}} }
});
</script>
</body>
</html>
