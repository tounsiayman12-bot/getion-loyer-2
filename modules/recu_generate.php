<?php
// modules/recu_generate.php — Génération reçu standalone (impression directe)
require_once __DIR__ . '/../config/db.php';

$pdo = getPDO();
$id  = (int)($_GET['id'] ?? 0);

$moisParam = $_GET['mois'] ?? date('Y-m');
if (!preg_match('/^\d{4}-\d{2}$/', $moisParam)) $moisParam = date('Y-m');
[$year, $month] = array_map('intval', explode('-', $moisParam));

if (!$id) die('ID locataire requis.');

$st = $pdo->prepare(
    "SELECT l.*, loc.nom_local, loc.adresse, loc.proprietaire, loc.cin_mf_proprietaire
     FROM locataires l JOIN locaux loc ON l.local_id = loc.id
     WHERE l.id = ?"
);
$st->execute([$id]);
$l = $st->fetch();
if (!$l) die('Locataire introuvable.');

// ── Calculs ───────────────────────────────────────────────────
switch ($l['frequence_paiement']) {
    case 'trimestre': $mult = 3; break;
    case 'semestre':  $mult = 6; break;
    default:          $mult = 1; break;
}
$brut  = round((float)$l['montant_mensuel'] * $mult, 3);
$taux  = (int)$l['retenue'];
$ret   = round($brut * $taux / 100, 3);
$net   = round($brut - $ret, 3);

// Période
$months_ar = [
    1=>'جانفي',2=>'فيفري',3=>'مارس',4=>'أفريل',5=>'ماي',6=>'جوان',
    7=>'جويلية',8=>'أوت',9=>'سبتمبر',10=>'أكتوبر',11=>'نوفمبر',12=>'ديسمبر'
];

switch ($l['frequence_paiement']) {
    case 'mois':
        $debut = new DateTime(sprintf('%04d-%02d-01', $year, $month));
        $fin   = (clone $debut)->modify('last day of this month');
        break;
    case 'trimestre':
        $debut = new DateTime($l['date_debut']);
        while ((int)$debut->format('Y') < $year ||
               ((int)$debut->format('Y') === $year && (int)$debut->format('m') < $month)) {
            $debut->modify('+3 months');
        }
        $fin = (clone $debut)->modify('+3 months -1 day');
        break;
    case 'semestre':
        $debut = new DateTime($l['date_debut']);
        while ((int)$debut->format('Y') < $year ||
               ((int)$debut->format('Y') === $year && (int)$debut->format('m') < $month)) {
            $debut->modify('+6 months');
        }
        $fin = (clone $debut)->modify('+6 months -1 day');
        break;
    default:
        $debut = new DateTime(sprintf('%04d-%02d-01', $year, $month));
        $fin   = (clone $debut)->modify('last day of this month');
}

function dayAr(int $day, DateTime $dt): string {
    $last = (int)(clone $dt)->modify('last day of this month')->format('d');
    if ($day === 1)    return 'غرة';
    if ($day === $last) return 'آخر';
    return (string)$day;
}

$months_ar_tbl = [
    1=>'جانفي',2=>'فيفري',3=>'مارس',4=>'أفريل',5=>'ماي',6=>'جوان',
    7=>'جويلية',8=>'أوت',9=>'سبتمبر',10=>'أكتوبر',11=>'نوفمبر',12=>'ديسمبر'
];

$debutAr = dayAr((int)$debut->format('d'), $debut) . ' ' . $months_ar_tbl[(int)$debut->format('m')] . ' ' . $debut->format('Y');
$finAr   = dayAr((int)$fin->format('d'), $fin)     . ' ' . $months_ar_tbl[(int)$fin->format('m')]   . ' ' . $fin->format('Y');

// Prochaine augmentation
$prochAug = null;
if ($l['date_derniere_augmentation']) {
    $lastA = new DateTime($l['date_derniere_augmentation']);
    $prochAug = (clone $lastA)->modify($l['augmentation_periode'] === 'deux_ans' ? '+2 years' : '+1 year')->format('d/m/Y');
}
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
  <meta charset="UTF-8">
  <title>وصل تسويغ - <?= htmlspecialchars($l['nom']) ?></title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Sans+Arabic:wght@400;600;700&family=IBM+Plex+Mono:wght@400;600&display=swap" rel="stylesheet">
  <style>
    * { box-sizing: border-box; margin: 0; padding: 0; }
    body {
      font-family: 'IBM Plex Sans Arabic', sans-serif;
      background: #f5f7fa;
      padding: 1rem;
      direction: rtl;
    }
    .recu {
      background: #fff;
      max-width: 700px;
      margin: 0 auto;
      border: 2px solid #1a3a5c;
      border-radius: 4px;
    }
    .recu-header {
      background: #0f2540;
      color: #fff;
      text-align: center;
      padding: 1rem;
    }
    .recu-header h1 { font-size: 1.5rem; font-weight: 700; }
    .recu-body { padding: 1.2rem 1.5rem; }
    .row {
      display: flex;
      padding: .55rem 0;
      border-bottom: 1px solid #f0f0f0;
      font-size: .95rem;
    }
    .row:last-child { border-bottom: none; }
    .lbl { font-weight: 700; color: #1a3a5c; min-width: 160px; }
    .val { flex: 1; }
    .city-date {
      text-align: center;
      padding: .8rem;
      background: #f8f9fa;
      border-top: 1px solid #ddd;
      border-bottom: 1px solid #ddd;
    }
    .bottom {
      display: grid;
      grid-template-columns: 1fr 1fr;
    }
    .sig {
      padding: 1.2rem;
      border-left: 1px solid #ddd;
    }
    .sig-title { font-weight: 700; color: #1a3a5c; margin-bottom: .8rem; }
    .sig-line { border-bottom: 1px dashed #aaa; height: 45px; margin-bottom: .6rem; }
    .stamp {
      border: 1.5px dashed #bbb;
      border-radius: 4px;
      height: 55px;
      display: flex;
      align-items: center;
      justify-content: center;
      color: #aaa;
      font-size: .75rem;
    }
    .calc { padding: 1.2rem; }
    .cr {
      display: flex;
      justify-content: space-between;
      padding: .4rem 0;
      font-size: .9rem;
      border-bottom: 1px solid #f5f5f5;
    }
    .cr:last-child { border-bottom: none; }
    .clbl { color: #6b7d8f; }
    .camt { font-family: 'IBM Plex Mono', monospace; font-weight: 600; }
    .total { margin-top: .5rem; padding-top: .6rem; border-top: 2px solid #1a3a5c; }
    .total .clbl { font-weight: 700; color: #1a3a5c; }
    .total .camt { font-size: 1.05rem; color: #1a3a5c; }
    .lettres {
      padding: .8rem 1.2rem;
      background: #e8f2fc;
      border-top: 1px solid #c5ddf5;
      text-align: center;
      font-size: .9rem;
      font-weight: 600;
      font-style: italic;
      color: #0f2540;
    }
    .aug {
      padding: .7rem 1.2rem;
      background: #fef9e7;
      border-top: 1px solid #fde99d;
      font-size: .8rem;
      color: #7d5000;
      text-align: center;
    }
    .footer-info {
      padding: .6rem 1.2rem;
      border-top: 1px solid #eee;
      font-size: .75rem;
      color: #888;
      text-align: center;
    }
    .no-print { margin-bottom: 1rem; }
    @media print {
      body { background: #fff; padding: 0; }
      .no-print { display: none !important; }
      .recu { border: 1.5px solid #000; }
      @page { size: A4; margin: 12mm 15mm; }
    }
  </style>
</head>
<body>

<div class="no-print" style="display:flex;gap:.7rem;justify-content:center;flex-direction:rtl">
  <button onclick="window.print()" style="padding:.55rem 1.2rem;background:#e67e22;color:#fff;border:none;border-radius:7px;cursor:pointer;font-size:.9rem;font-family:inherit">🖨️ طباعة</button>
  <button onclick="window.close()" style="padding:.55rem 1.2rem;background:#eee;border:none;border-radius:7px;cursor:pointer;font-size:.9rem">إغلاق</button>
</div>

<div class="recu">
  <div class="recu-header">
    <h1>وصل تسويغ محل</h1>
  </div>

  <div class="recu-body">
    <div class="row">
      <span class="lbl">استلمت من :</span>
      <span class="val"><?= htmlspecialchars($l['nom']) ?></span>
    </div>
    <div class="row">
      <span class="lbl">مبلغا قدره :</span>
      <span class="val" id="lettres_body" style="font-style:italic;font-weight:600;color:#1a3a5c">—</span>
    </div>
    <div class="row">
      <span class="lbl">معلوم كراء محل :</span>
      <span class="val"><?= htmlspecialchars($l['type_local']) ?></span>
    </div>
    <div class="row">
      <span class="lbl">الكائن بـ :</span>
      <span class="val"><?= htmlspecialchars($l['adresse']) ?></span>
    </div>
    <div class="row">
      <span class="lbl">الفترة من :</span>
      <span class="val"><?= htmlspecialchars($debutAr) ?></span>
    </div>
    <div class="row">
      <span class="lbl">إلى :</span>
      <span class="val"><?= htmlspecialchars($finAr) ?></span>
    </div>
  </div>

  <div class="city-date">
    تونس في : <?= date('d/m/Y') ?>
  </div>

  <div class="bottom">
    <div class="sig">
      <div class="sig-title">إمضاء المؤجـر :</div>
      <div class="sig-line"></div>
      <div class="sig-line"></div>
      <div class="stamp">طابع جبائي 1.000 د.ت</div>
    </div>

    <div class="calc">
      <div class="cr">
        <span class="clbl">المبلغ الخام :</span>
        <span class="camt"><?= number_format($brut,3,',', ' ') ?> د.ت</span>
      </div>
      <?php if ($taux > 0): ?>
      <div class="cr">
        <span class="clbl">خصم <?= $taux ?>% :</span>
        <span class="camt" style="color:#e74c3c">- <?= number_format($ret,3,',', ' ') ?> د.ت</span>
      </div>
      <?php endif; ?>
      <div class="cr">
        <span class="clbl">سنديك :</span>
        <span class="camt">0,000 د.ت</span>
      </div>
      <div class="cr total">
        <span class="clbl">الصافي المستحق :</span>
        <span class="camt"><?= number_format($net,3,',', ' ') ?> د.ت</span>
      </div>
    </div>
  </div>

  <div class="lettres" id="lettres_footer">—</div>

  <?php if ((float)$l['augmentation_montant'] > 0): ?>
  <div class="aug">
    تذكير : الزيادة <?= number_format((float)$l['augmentation_montant'],3,',', ' ') ?> د.ت
    كل <?= $l['augmentation_periode'] === 'deux_ans' ? 'سنتين' : 'سنة' ?>
    | آخر زيادة : <?= htmlspecialchars($l['date_derniere_augmentation'] ?? '—') ?>
    | القادمة : <?= htmlspecialchars($prochAug ?? '—') ?>
  </div>
  <?php endif; ?>

  <div class="footer-info">
    المؤجر : <?= htmlspecialchars($l['proprietaire']) ?> — <?= htmlspecialchars($l['cin_mf_proprietaire']) ?>
  </div>
</div>

<script src="../assets/js/recu_calc.js"></script>
<script>
document.addEventListener('DOMContentLoaded', () => {
  const net = <?= $net ?>;
  const txt = numberToArabicWords(net);
  document.getElementById('lettres_body').textContent  = txt;
  document.getElementById('lettres_footer').textContent = txt;
});
</script>
</body>
</html>
