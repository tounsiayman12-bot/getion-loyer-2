<?php
// loyer.php — Génération des reçus mensuels
require_once __DIR__ . '/config/db.php';

$pageTitle = 'Loyer / Reçus';
$activeNav = 'loyer';
$baseUrl   = '';
$extraScripts = ['assets/js/recu_calc.js'];

$pdo = getPDO();

// ── Navigation mois ───────────────────────────────────────────
$moisParam = $_GET['mois'] ?? date('Y-m');
if (!preg_match('/^\d{4}-\d{2}$/', $moisParam)) {
    $moisParam = date('Y-m');
}
[$year, $month] = array_map('intval', explode('-', $moisParam));

// Mois précédent / suivant
$prevDt = new DateTime("$year-$month-01");
$prevDt->modify('-1 month');
$nextDt = new DateTime("$year-$month-01");
$nextDt->modify('+1 month');
$prevMois = $prevDt->format('Y-m');
$nextMois = $nextDt->format('Y-m');

// Noms des mois en arabe et français
$moisArabe = [
    1=>'جانفي',2=>'فيفري',3=>'مارس',4=>'أفريل',5=>'ماي',6=>'جوان',
    7=>'جويلية',8=>'أوت',9=>'سبتمبر',10=>'أكتوبر',11=>'نوفمبر',12=>'ديسمبر'
];
$moisFr = [
    1=>'Janvier',2=>'Février',3=>'Mars',4=>'Avril',5=>'Mai',6=>'Juin',
    7=>'Juillet',8=>'Août',9=>'Septembre',10=>'Octobre',11=>'Novembre',12=>'Décembre'
];

// ── Fonctions métier ──────────────────────────────────────────
function isRentDueThisMonth(array $loc, int $year, int $month): bool {
    $dateDebut = new DateTime($loc['date_debut']);
    $debutYear  = (int)$dateDebut->format('Y');
    $debutMonth = (int)$dateDebut->format('m');
    $monthsElapsed = ($year - $debutYear) * 12 + ($month - $debutMonth);
    if ($monthsElapsed < 0) return false;
    switch ($loc['frequence_paiement']) {
        case 'trimestre': $period = 3; break;
        case 'semestre':  $period = 6; break;
        default:          $period = 1; break;
    }
    return $monthsElapsed % $period === 0;
}

function getPeriodeDates(array $loc, int $year, int $month): array {
    $months_ar = [
        1=>'جانفي',2=>'فيفري',3=>'مارس',4=>'أفريل',5=>'ماي',6=>'جوان',
        7=>'جويلية',8=>'أوت',9=>'سبتمبر',10=>'أكتوبر',11=>'نوفمبر',12=>'ديسمبر'
    ];

    switch ($loc['frequence_paiement']) {
        case 'mois':
            $debut = new DateTime(sprintf('%04d-%02d-01', $year, $month));
            $fin   = (clone $debut)->modify('last day of this month');
            break;

        case 'trimestre':
            $debut = new DateTime($loc['date_debut']);
            while (
                (int)$debut->format('Y') < $year ||
                ((int)$debut->format('Y') === $year && (int)$debut->format('m') < $month)
            ) { $debut->modify('+3 months'); }
            $fin = (clone $debut)->modify('+3 months -1 day');
            break;

        case 'semestre':
            $debut = new DateTime($loc['date_debut']);
            while (
                (int)$debut->format('Y') < $year ||
                ((int)$debut->format('Y') === $year && (int)$debut->format('m') < $month)
            ) { $debut->modify('+6 months'); }
            $fin = (clone $debut)->modify('+6 months -1 day');
            break;

        default:
            $debut = new DateTime(sprintf('%04d-%02d-01', $year, $month));
            $fin   = (clone $debut)->modify('last day of this month');
    }

    function dayToAr(int $day, DateTime $date, array $months_ar): string {
        $lastDay = (int)(clone $date)->modify('last day of this month')->format('d');
        if ($day === 1) return 'غرة';
        if ($day === $lastDay) return 'آخر';
        return (string)$day;
    }

    $dDay = (int)$debut->format('d');
    $fDay = (int)$fin->format('d');
    $debutAr = dayToAr($dDay, $debut, $months_ar) . ' ' . $months_ar[(int)$debut->format('m')] . ' ' . $debut->format('Y');
    $finAr   = dayToAr($fDay, $fin, $months_ar)   . ' ' . $months_ar[(int)$fin->format('m')]   . ' ' . $fin->format('Y');

    return [
        'debut'    => $debut->format('Y-m-d'),
        'fin'      => $fin->format('Y-m-d'),
        'debut_ar' => $debutAr,
        'fin_ar'   => $finAr,
    ];
}

function getMultiplicateur(string $freq): int {
    switch ($freq) {
        case 'trimestre': return 3;
        case 'semestre':  return 6;
        default:          return 1;
    }
}

function getProchAug(array $loc): ?string {
    if (empty($loc['date_derniere_augmentation'])) return null;
    $last = new DateTime($loc['date_derniere_augmentation']);
    $intv = $loc['augmentation_periode'] === 'deux_ans' ? '+2 years' : '+1 year';
    return (clone $last)->modify($intv)->format('d/m/Y');
}

// ── Récupérer tous les locataires actifs ──────────────────────
$tous = $pdo->query(
    "SELECT l.*, loc.nom_local, loc.adresse, loc.proprietaire, loc.cin_mf_proprietaire
     FROM locataires l
     JOIN locaux loc ON l.local_id = loc.id
     WHERE l.actif = 1
     ORDER BY l.nom ASC"
)->fetchAll();

$locatairesDuMois = array_filter($tous, function($l) use ($year, $month) {
    return isRentDueThisMonth($l, $year, $month);
});
$locatairesDuMois = array_values($locatairesDuMois);

// ── Affichage reçu unique demandé ─────────────────────────────
$recuId = (int)($_GET['recu'] ?? 0);
$recuLocataire = null;
if ($recuId) {
    foreach ($locatairesDuMois as $l) {
        if ((int)$l['id'] === $recuId) {
            $recuLocataire = $l;
            break;
        }
    }
    // Si pas dans le mois, chercher quand même
    if (!$recuLocataire) {
        $st = $pdo->prepare(
            "SELECT l.*, loc.nom_local, loc.adresse, loc.proprietaire, loc.cin_mf_proprietaire
             FROM locataires l JOIN locaux loc ON l.local_id = loc.id
             WHERE l.id = ?"
        );
        $st->execute([$recuId]);
        $recuLocataire = $st->fetch() ?: null;
    }
}

include __DIR__ . '/modules/layout.php';

// ── Helper : badge fréquence ──────────────────────────────────
function freqBadge(string $f): string {
    switch ($f) {
        case 'trimestre': return '<span class="badge badge-orange">🟠 Trimestriel</span>';
        case 'semestre':  return '<span class="badge badge-purple">🟣 Semestriel</span>';
        default:          return '<span class="badge badge-blue">🔵 Mensuel</span>';
    }
}
?>

<?php if ($recuLocataire): ?>
  <!-- ═══════════════════════════════════════════════════════════
       VUE REÇU INDIVIDUEL
  ════════════════════════════════════════════════════════════ -->
  <?php
    $l       = $recuLocataire;
    $periode = getPeriodeDates($l, $year, $month);
    $mult    = getMultiplicateur($l['frequence_paiement']);
    $brut    = round((float)$l['montant_mensuel'] * $mult, 3);
    $taux    = (int)$l['retenue'];
    $retenue = round($brut * $taux / 100, 3);
    $syndic  = 0.0;
    $net     = round($brut - $retenue + $syndic, 3);
    $prochAug = getProchAug($l);
    $dateEmission = date('d/m/Y');
    $ville = 'تونس';

    // Noms mois arabes
    $moisArTbl = [
        1=>'جانفي',2=>'فيفري',3=>'مارس',4=>'أفريل',5=>'ماي',6=>'جوان',
        7=>'جويلية',8=>'أوت',9=>'سبتمبر',10=>'أكتوبر',11=>'نوفمبر',12=>'ديسمبر'
    ];
  ?>

  <div class="flex items-center justify-between mb-3 no-print">
    <a href="loyer.php?mois=<?= esc($moisParam) ?>" class="btn btn-outline">
      ← Retour aux reçus
    </a>
    <div class="flex gap-2">
      <button onclick="window.print()" class="btn btn-orange">
        🖨️ Imprimer
      </button>
    </div>
  </div>

  <!-- REÇU ARABE -->
  <div class="recu-wrapper">
    <div class="recu-card">

      <!-- En-tête -->
      <div class="recu-header">
        <h1>وصل تسويغ محل</h1>
        <div class="recu-subtitle">Reçu de Loyer</div>
      </div>

      <!-- Corps -->
      <div class="recu-body">

        <div class="recu-row">
          <span class="recu-label">استلمت من :</span>
          <span class="recu-value"><?= esc($l['nom']) ?></span>
        </div>

        <div class="recu-row">
          <span class="recu-label">مبلغا قدره :</span>
          <span class="recu-value" id="disp_lettres" style="font-style:italic;color:var(--navy);font-weight:600">
            <!-- rempli par JS -->
          </span>
        </div>

        <div class="recu-row">
          <span class="recu-label">معلوم كراء محل :</span>
          <span class="recu-value"><?= esc($l['type_local']) ?></span>
        </div>

        <div class="recu-row">
          <span class="recu-label">الكائن بـ :</span>
          <span class="recu-value"><?= esc($l['adresse']) ?></span>
        </div>

        <div class="recu-row">
          <span class="recu-label">الفترة من :</span>
          <span class="recu-value"><?= esc($periode['debut_ar']) ?></span>
        </div>

        <div class="recu-row">
          <span class="recu-label">إلى :</span>
          <span class="recu-value"><?= esc($periode['fin_ar']) ?></span>
        </div>

      </div><!-- /.recu-body -->

      <!-- Ville & Date -->
      <div class="recu-city-date">
        <span contenteditable="true" id="inp_ville" style="border-bottom:1.5px dashed var(--orange);padding:0 .3rem;outline:none"><?= esc($ville) ?></span>
        في :
        <span contenteditable="true" id="inp_date_emission" style="border-bottom:1.5px dashed var(--orange);padding:0 .3rem;outline:none"><?= esc($dateEmission) ?></span>
      </div>

      <!-- Signature + Calculs -->
      <div class="recu-bottom">

        <!-- Signature (à gauche en RTL = colonne droite visuellement) -->
        <div class="recu-signature" style="order:2">
          <div class="sig-title">إمضاء المؤجـر :</div>
          <div class="sig-lines" style="height:50px"></div>
          <div class="sig-lines" style="height:50px"></div>
          <div class="stamp-box">طابع جبائي 1.000 د.ت</div>
        </div>

        <!-- Calculs -->
        <div class="recu-calc" style="order:1">

          <div class="calc-row">
            <span class="calc-label">المبلغ الخام :</span>
            <span class="calc-amount">
              <input type="number" id="inp_brut" value="<?= number_format($brut,3,'.','')?>"
                     step="0.001" min="0" style="width:110px"> د.ت
            </span>
          </div>

          <div class="calc-row">
            <span class="calc-label">
              خصم من المورد
              (<input type="number" id="inp_retenue_taux" value="<?= $taux ?>"
                      step="1" min="0" max="100" style="width:55px">%) :
            </span>
            <span class="calc-amount" id="disp_retenue_mt" style="color:var(--red)">
              - <?= number_format($retenue,3,',','') ?> د.ت
            </span>
          </div>

          <div class="calc-row">
            <span class="calc-label">سنديك :</span>
            <span class="calc-amount">
              <input type="number" id="inp_syndic" value="0.000"
                     step="0.001" min="0" style="width:110px"> د.ت
            </span>
          </div>

          <div class="calc-row">
            <span class="calc-label">طابع جبائي :</span>
            <span class="calc-amount">
              <input type="number" id="inp_timbre" value="1.000"
                     step="0.001" min="0" style="width:110px"> د.ت
            </span>
          </div>

          <div class="calc-row calc-total">
            <span class="calc-label">الصافي المستحق :</span>
            <span class="calc-amount" id="disp_net">
              <?= number_format($net,3,',','  ') ?> د.ت
            </span>
          </div>

        </div><!-- /.recu-calc -->
      </div><!-- /.recu-bottom -->

      <!-- Montant en lettres -->
      <div class="recu-montant-lettres" id="disp_lettres_footer">
        <!-- rempli par JS -->
      </div>

      <!-- Augmentation -->
      <?php if ((float)$l['augmentation_montant'] > 0): ?>
      <div class="recu-augmentation">
        تذكير : الزيادة
        <?= formatTND((float)$l['augmentation_montant']) ?> د.ت
        كل
        <?= $l['augmentation_periode'] === 'deux_ans' ? 'سنتين' : 'سنة' ?>
        |
        آخر زيادة : <?= esc($l['date_derniere_augmentation'] ?? '—') ?>
        &nbsp;|&nbsp;
        القادمة : <?= esc($prochAug ?? '—') ?>
      </div>
      <?php endif; ?>

      <!-- Infos propriétaire (bas de reçu) -->
      <div style="padding:.6rem 1.5rem;border-top:1px solid var(--border);text-align:center;font-size:.75rem;color:var(--muted)">
        المؤجر : <?= esc($l['proprietaire']) ?> — <?= esc($l['cin_mf_proprietaire']) ?>
      </div>

    </div><!-- /.recu-card -->
  </div><!-- /.recu-wrapper -->

  <!-- Champs cachés pour sauvegarde -->
  <input type="hidden" id="h_montant_net"    value="">
  <input type="hidden" id="h_retenue_montant" value="">

  <script>
  // Sync les deux zones de lettres
  document.addEventListener('DOMContentLoaded', () => {
    function syncLettres() {
      const txt = document.getElementById('disp_lettres')?.textContent || '';
      const footer = document.getElementById('disp_lettres_footer');
      if (footer) footer.textContent = txt;
    }
    // Observer
    const obs = new MutationObserver(syncLettres);
    const el  = document.getElementById('disp_lettres');
    if (el) obs.observe(el, { childList:true, subtree:true, characterData:true });
    syncLettres();
  });
  </script>

<?php else: ?>
  <!-- ═══════════════════════════════════════════════════════════
       LISTE DES REÇUS DU MOIS
  ════════════════════════════════════════════════════════════ -->

  <!-- En-tête avec navigation mois -->
  <div class="flex items-center justify-between mb-3">
    <div>
      <h1 style="font-size:1.2rem;font-weight:800;color:var(--navy);">
        💰 Reçus du mois
      </h1>
      <div style="font-family:var(--font-ar);font-size:1rem;color:var(--muted);direction:rtl;margin-top:.2rem">
        <?= $moisArabe[$month] ?> <?= $year ?>
      </div>
    </div>

    <div class="flex items-center gap-3">
      <div class="month-nav">
        <a href="loyer.php?mois=<?= esc($prevMois) ?>" class="btn btn-outline btn-sm">‹ Précédent</a>
        <div class="month-label"><?= $moisFr[$month] ?> <?= $year ?></div>
        <a href="loyer.php?mois=<?= esc($nextMois) ?>" class="btn btn-outline btn-sm">Suivant ›</a>
      </div>
      <?php if (!empty($locatairesDuMois)): ?>
        <button onclick="window.print()" class="btn btn-orange no-print">
          🖨️ Imprimer tous
        </button>
      <?php endif; ?>
    </div>
  </div>

  <!-- Compteur -->
  <div class="alert alert-info mb-3">
    <span class="alert-icon">📋</span>
    <span>
      <strong><?= count($locatairesDuMois) ?> reçu(s)</strong> à générer pour
      <?= $moisFr[$month] ?> <?= $year ?>
      <?php if (count($locatairesDuMois) === 0): ?>
        — Aucun loyer dû ce mois (vérifiez les dates et fréquences).
      <?php endif; ?>
    </span>
  </div>

  <!-- Liste des reçus -->
  <div class="card">
    <?php foreach ($locatairesDuMois as $l):
      $mult = getMultiplicateur($l['frequence_paiement']);
      $brut = (float)$l['montant_mensuel'] * $mult;
      $taux = (int)$l['retenue'];
      $ret  = $brut * $taux / 100;
      $net  = $brut - $ret;
      $initiale = mb_strtoupper(mb_substr($l['nom'], 0, 1, 'UTF-8'), 'UTF-8');
    ?>
    <div class="recu-list-item">
      <div class="recu-list-left">
        <div class="recu-list-avatar"><?= esc($initiale) ?></div>
        <div>
          <div class="recu-list-name"><?= esc($l['nom']) ?></div>
          <div class="recu-list-addr">
            <?= esc($l['nom_local']) ?> — <?= esc($l['adresse']) ?>
          </div>
          <div style="margin-top:.3rem">
            <?= freqBadge($l['frequence_paiement']) ?>
            <?php if ($taux > 0): ?>
              <span class="badge badge-orange">Retenue <?= $taux ?>%</span>
            <?php endif; ?>
          </div>
        </div>
      </div>

      <div class="recu-list-right">
        <div class="recu-list-amount">
          <div class="font-mono" style="font-size:1rem;font-weight:800;color:var(--navy)">
            <?= formatTND($brut) ?> TND
          </div>
          <?php if ($taux > 0): ?>
            <div style="font-size:.75rem;color:var(--muted)">
              Net : <?= formatTND($net) ?> TND
            </div>
          <?php endif; ?>
        </div>

        <a href="loyer.php?mois=<?= esc($moisParam) ?>&recu=<?= (int)$l['id'] ?>"
           class="btn btn-primary btn-sm no-print">
          👁 Voir le reçu
        </a>
        <a href="loyer.php?mois=<?= esc($moisParam) ?>&recu=<?= (int)$l['id'] ?>&print=1"
           class="btn btn-outline btn-sm no-print" target="_blank">
          🖨️ Imprimer
        </a>
      </div>
    </div>
    <?php endforeach; ?>

    <?php if (empty($locatairesDuMois)): ?>
      <div style="padding:3rem;text-align:center;color:var(--muted);">
        <div style="font-size:3rem;margin-bottom:1rem">📭</div>
        <div>Aucun loyer dû pour ce mois.</div>
        <div class="text-sm mt-1">Naviguez avec les boutons ‹ › pour voir d'autres mois.</div>
      </div>
    <?php endif; ?>
  </div>

<?php endif; // reçu individuel / liste ?>

<?php include __DIR__ . '/modules/layout_footer.php'; ?>
