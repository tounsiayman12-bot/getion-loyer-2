<?php
// modules/local_detail.php — Détail d'un local (3 onglets)
require_once __DIR__ . '/../config/db.php';

$baseUrl   = '../';
$pageTitle = 'Détail Local';
$activeNav = 'locaux';

$pdo = getPDO();
$id  = (int)($_GET['id'] ?? 0);

if (!$id) { header('Location: ../locaux.php'); exit; }

$local = $pdo->prepare("SELECT * FROM locaux WHERE id = ?");
$local->execute([$id]);
$local = $local->fetch();
if (!$local) { header('Location: ../locaux.php'); exit; }

$pageTitle  = esc($local['nom_local']);
$breadcrumb = 'Détail';

// ── Locataire actif ───────────────────────────────────────────
$locataireActif = $pdo->prepare(
    "SELECT * FROM locataires WHERE local_id = ? AND actif = 1 LIMIT 1"
);
$locataireActif->execute([$id]);
$locataireActif = $locataireActif->fetch();

// ── Archives ──────────────────────────────────────────────────
$archives = $pdo->prepare(
    "SELECT * FROM archives_contrats WHERE local_id = ? ORDER BY date_archive DESC"
);
$archives->execute([$id]);
$archives = $archives->fetchAll();

$errors  = [];
$success = '';

// ── POST : Nouveau locataire ──────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add_locataire') {
    $nom        = trim($_POST['nom']          ?? '');
    $cin        = trim($_POST['cin']          ?? '');
    $tel        = trim($_POST['num_tel']      ?? '');
    $mf         = trim($_POST['mf']           ?? '');
    $montant    = (float)($_POST['montant_mensuel'] ?? 0);
    $freq       = $_POST['frequence_paiement'] ?? 'mois';
    $retenue    = (int)($_POST['retenue']     ?? 0);
    $aug_mt     = (float)($_POST['augmentation_montant'] ?? 0);
    $aug_per    = $_POST['augmentation_periode'] ?? 'annee';
    $type_local = trim($_POST['type_local']   ?? '');
    $date_debut = trim($_POST['date_debut']   ?? '');

    if ($nom === '')        $errors[] = 'Le nom est obligatoire.';
    if ($montant <= 0)      $errors[] = 'Le montant mensuel est obligatoire.';
    if ($date_debut === '') $errors[] = 'La date de début est obligatoire.';

    // Upload contrat
    $contrat_path = null;
    if (!empty($_FILES['contrat']['name'])) {
        $allowed = ['pdf', 'doc', 'docx'];
        $ext = strtolower(pathinfo($_FILES['contrat']['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, $allowed)) {
            $errors[] = 'Contrat : type non autorisé (pdf, doc, docx).';
        } elseif ($_FILES['contrat']['size'] > 10 * 1024 * 1024) {
            $errors[] = 'Contrat : fichier trop volumineux (max 10 Mo).';
        } else {
            $dir = __DIR__ . '/../uploads/contrats/';
            if (!is_dir($dir)) mkdir($dir, 0755, true);
            $fname = uniqid('contrat_') . '.' . $ext;
            if (move_uploaded_file($_FILES['contrat']['tmp_name'], $dir . $fname)) {
                $contrat_path = 'uploads/contrats/' . $fname;
            }
        }
    }

    if (empty($errors)) {
        // Archiver le locataire actif existant
        if ($locataireActif) {
            $archiveData = json_encode($locataireActif, JSON_UNESCAPED_UNICODE);
            $stmtArch = $pdo->prepare(
                "INSERT INTO archives_contrats (local_id, locataire_data, date_archive)
                 VALUES (?, ?, NOW())"
            );
            $stmtArch->execute([$id, $archiveData]);

            $stmtDeact = $pdo->prepare("UPDATE locataires SET actif = 0 WHERE id = ?");
            $stmtDeact->execute([$locataireActif['id']]);
        }

        // Retenue auto
        if ($mf !== '') $retenue = 10;

        $stmtIns = $pdo->prepare(
            "INSERT INTO locataires
             (local_id, nom, cin, num_tel, mf, montant_mensuel, frequence_paiement,
              retenue, augmentation_montant, augmentation_periode, type_local,
              contrat_path, date_debut, date_derniere_augmentation, actif)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,1)"
        );
        $stmtIns->execute([
            $id, $nom, $cin, $tel, $mf, $montant, $freq,
            $retenue, $aug_mt, $aug_per, $type_local,
            $contrat_path, $date_debut, $date_debut,
        ]);

        $success = 'Locataire « ' . $nom . ' » ajouté avec succès.';
        // Reload
        header("Location: local_detail.php?id={$id}&tab=actuel&ok=1");
        exit;
    }
}

$activeTab = $_GET['tab'] ?? 'actuel';
include __DIR__ . '/../modules/layout.php';
?>

<!-- ── Local Header ──────────────────────────────────────────── -->
<div class="local-header">
  <div>
    <h2>🏢 <?= esc($local['nom_local']) ?></h2>
    <p><?= esc($local['adresse']) ?></p>
  </div>
  <div style="text-align:right">
    <div style="font-size:.8rem;opacity:.7">Propriétaire</div>
    <div style="font-weight:700"><?= esc($local['proprietaire']) ?></div>
    <div style="font-size:.8rem;opacity:.7"><?= esc($local['cin_mf_proprietaire']) ?></div>
  </div>
</div>

<!-- Flash -->
<?php if (isset($_GET['ok'])): ?>
  <div class="alert alert-success mb-2" data-auto-close>✅ Locataire ajouté avec succès.</div>
<?php endif; ?>
<?php if ($success): ?>
  <div class="alert alert-success mb-2" data-auto-close>✅ <?= esc($success) ?></div>
<?php endif; ?>
<?php foreach ($errors as $e): ?>
  <div class="alert alert-error mb-1">❌ <?= esc($e) ?></div>
<?php endforeach; ?>

<!-- ── Tabs ──────────────────────────────────────────────────── -->
<div class="tab-container">
  <div class="tabs">
    <button class="tab-btn <?= $activeTab==='archive' ? 'active':'' ?>"
            data-tab="archive" onclick="setTab('archive')">
      🗂️ Archive contrats
      <span class="badge badge-gray" style="margin-left:.3rem"><?= count($archives) ?></span>
    </button>
    <button class="tab-btn <?= $activeTab==='actuel' ? 'active':'' ?>"
            data-tab="actuel" onclick="setTab('actuel')">
      👤 Locataire actuel
    </button>
    <button class="tab-btn <?= $activeTab==='nouveau' ? 'active':'' ?>"
            data-tab="nouveau" onclick="setTab('nouveau')">
      ➕ Nouveau locataire
    </button>
  </div>

  <!-- ── Tab 1 : Archive ──────────────────────────────────────── -->
  <div class="tab-panel <?= $activeTab==='archive' ? 'active':'' ?>" id="tab-archive">
    <div class="card">
      <div class="card-header"><h3>🗂️ Historique des locataires</h3></div>
      <?php if (empty($archives)): ?>
        <div class="card-body text-muted">Aucun historique pour ce local.</div>
      <?php else: ?>
      <div class="table-wrap">
        <table class="data-table">
          <thead>
            <tr>
              <th>Nom</th><th>CIN</th><th>MF</th>
              <th>Montant</th><th>Fréquence</th>
              <th>Date début</th><th>Archivé le</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($archives as $arch):
              $d = json_decode($arch['locataire_data'], true);
            ?>
            <tr>
              <td><strong><?= esc($d['nom'] ?? '—') ?></strong></td>
              <td><?= esc($d['cin'] ?? '—') ?></td>
              <td><?= esc($d['mf'] ?? '—') ?: '<span class="text-muted">Particulier</span>' ?></td>
              <td class="font-mono"><?= formatTND((float)($d['montant_mensuel'] ?? 0)) ?> TND</td>
              <td><span class="badge badge-blue"><?= esc($d['frequence_paiement'] ?? '') ?></span></td>
              <td><?= esc($d['date_debut'] ?? '—') ?></td>
              <td class="text-muted"><?= esc(substr($arch['date_archive'], 0, 10)) ?></td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php endif; ?>
    </div>
  </div>

  <!-- ── Tab 2 : Locataire actuel ─────────────────────────────── -->
  <div class="tab-panel <?= $activeTab==='actuel' ? 'active':'' ?>" id="tab-actuel">
    <?php if (!$locataireActif): ?>
      <div class="card card-body text-muted" style="padding:2rem;text-align:center;">
        🔑 Ce local est vacant. Ajoutez un locataire via l'onglet « Nouveau locataire ».
      </div>
    <?php else: $l = $locataireActif; ?>
    <div class="card">
      <div class="card-header">
        <h3>👤 <?= esc($l['nom']) ?></h3>
        <div class="flex gap-2">
          <?php if ($l['contrat_path']): ?>
            <a href="../<?= esc($l['contrat_path']) ?>" class="btn btn-outline btn-sm"
               target="_blank">📄 Contrat</a>
          <?php endif; ?>
          <a href="../loyer.php?locataire=<?= $l['id'] ?>"
             class="btn btn-orange btn-sm">🧾 Générer reçu</a>
        </div>
      </div>
      <div class="card-body">
        <div class="form-grid" style="pointer-events:none">

          <div class="form-group">
            <label>Nom complet</label>
            <input type="text" value="<?= esc($l['nom']) ?>" readonly>
          </div>
          <div class="form-group">
            <label>CIN</label>
            <input type="text" value="<?= esc($l['cin']) ?>" readonly>
          </div>
          <div class="form-group">
            <label>Téléphone</label>
            <input type="text" value="<?= esc($l['num_tel']) ?>" readonly>
          </div>
          <div class="form-group">
            <label>Matricule Fiscal</label>
            <input type="text" value="<?= esc($l['mf']) ?: 'Particulier' ?>" readonly>
          </div>
          <div class="form-group">
            <label>Montant mensuel</label>
            <input type="text" value="<?= formatTND((float)$l['montant_mensuel']) ?> TND" readonly>
          </div>
          <div class="form-group">
            <label>Fréquence</label>
            <input type="text" value="<?= esc($l['frequence_paiement']) ?>" readonly>
          </div>
          <div class="form-group">
            <label>Retenue à la source</label>
            <input type="text" value="<?= (int)$l['retenue'] ?>%" readonly>
          </div>
          <div class="form-group">
            <label>Type de local</label>
            <input type="text" value="<?= esc($l['type_local']) ?>" readonly>
          </div>
          <div class="form-group">
            <label>Date début contrat</label>
            <input type="text" value="<?= esc($l['date_debut']) ?>" readonly>
          </div>
          <div class="form-group">
            <label>Augmentation</label>
            <input type="text"
              value="<?= formatTND((float)$l['augmentation_montant']) ?> TND / <?= esc($l['augmentation_periode']) ?>"
              readonly>
          </div>
          <?php
          if ($l['date_derniere_augmentation']) {
              $lastA = new DateTime($l['date_derniere_augmentation']);
              $interval = $l['augmentation_periode'] === 'deux_ans' ? '+2 years' : '+1 year';
              $nextA = (clone $lastA)->modify($interval);
          }
          ?>
          <div class="form-group">
            <label>Prochaine augmentation</label>
            <input type="text"
              value="<?= isset($nextA) ? $nextA->format('d/m/Y') : '—' ?>"
              readonly
              style="<?= (isset($nextA) && $nextA <= new DateTime('+30 days') && $nextA >= new DateTime()) ? 'border-color:var(--yellow);background:#fffbe6' : '' ?>">
          </div>
        </div>
      </div>
    </div>
    <?php endif; ?>
  </div>

  <!-- ── Tab 3 : Nouveau locataire ────────────────────────────── -->
  <div class="tab-panel <?= $activeTab==='nouveau' ? 'active':'' ?>" id="tab-nouveau">
    <?php if ($locataireActif): ?>
      <div class="alert alert-warning mb-2">
        ⚠️ Ce local est actuellement occupé par <strong><?= esc($locataireActif['nom']) ?></strong>.
        L'ajout d'un nouveau locataire archivera automatiquement le locataire actuel.
      </div>
    <?php endif; ?>

    <div class="card">
      <div class="card-header"><h3>➕ Nouveau locataire</h3></div>
      <form method="POST" enctype="multipart/form-data" class="card-body" id="form-new-loc">
        <input type="hidden" name="action" value="add_locataire">
        <div class="form-grid">

          <div class="form-group">
            <label class="required" for="nom">Nom complet</label>
            <input type="text" id="nom" name="nom" required
                   placeholder="Prénom Nom / Raison sociale">
          </div>

          <div class="form-group">
            <label for="cin">CIN</label>
            <input type="text" id="cin" name="cin" placeholder="08123456">
          </div>

          <div class="form-group">
            <label for="num_tel">Téléphone</label>
            <input type="tel" id="num_tel" name="num_tel" placeholder="+216 XX XXX XXX">
          </div>

          <div class="form-group">
            <label for="mf">Matricule Fiscal (MF)</label>
            <input type="text" id="mf" name="mf" placeholder="Laisser vide si particulier">
            <div class="form-help">Si renseigné → retenue 10% automatique</div>
          </div>

          <div class="form-group">
            <label class="required" for="montant_mensuel">Montant mensuel (TND)</label>
            <input type="number" id="montant_mensuel" name="montant_mensuel"
                   step="0.001" min="0" placeholder="0.000" required>
          </div>

          <div class="form-group">
            <label for="frequence_paiement">Fréquence de paiement</label>
            <select id="frequence_paiement" name="frequence_paiement">
              <option value="mois">Mensuel</option>
              <option value="trimestre">Trimestriel</option>
              <option value="semestre">Semestriel</option>
            </select>
          </div>

          <div class="form-group">
            <label for="retenue">Retenue à la source</label>
            <select id="retenue" name="retenue">
              <option value="0">0% — Particulier</option>
              <option value="10">10% — Société / MF</option>
            </select>
          </div>

          <div class="form-group">
            <label for="type_local">Type de local</label>
            <select id="type_local" name="type_local">
              <option>Magasin commercial</option>
              <option>Appartement</option>
              <option>Bureau professionnel</option>
              <option>Garage</option>
              <option>Entrepôt</option>
              <option>Terrain</option>
              <option>Autre</option>
            </select>
          </div>

          <div class="form-group">
            <label for="augmentation_montant">Augmentation (TND)</label>
            <input type="number" id="augmentation_montant" name="augmentation_montant"
                   step="0.001" min="0" value="0.000">
          </div>

          <div class="form-group">
            <label for="augmentation_periode">Période d'augmentation</label>
            <select id="augmentation_periode" name="augmentation_periode">
              <option value="annee">Chaque année</option>
              <option value="deux_ans">Chaque 2 ans</option>
            </select>
          </div>

          <div class="form-group">
            <label class="required" for="date_debut">Date de début du contrat</label>
            <input type="date" id="date_debut" name="date_debut" required>
          </div>

          <div class="form-group full">
            <label>Contrat (PDF ou Word)</label>
            <div class="file-upload-area">
              <input type="file" name="contrat" accept=".pdf,.doc,.docx">
              <div style="font-size:2rem">📑</div>
              <div class="file-label" style="margin-top:.5rem;font-size:.85rem;color:var(--muted);">
                Glissez le contrat ou cliquez pour sélectionner<br>
                <small>PDF, DOC, DOCX — max 10 Mo</small>
              </div>
            </div>
          </div>
        </div>

        <div class="flex gap-3 mt-3">
          <button type="submit" class="btn btn-orange btn-lg">
            💾 Enregistrer le locataire
          </button>
          <button type="reset" class="btn btn-outline">Réinitialiser</button>
        </div>
      </form>
    </div>
  </div>
</div><!-- /.tab-container -->

<div class="mt-3">
  <a href="../locaux.php" class="btn btn-ghost">← Retour aux locaux</a>
</div>

<script>
function setTab(name) {
  document.querySelectorAll('.tab-btn').forEach(b => b.classList.remove('active'));
  document.querySelectorAll('.tab-panel').forEach(p => p.classList.remove('active'));
  document.querySelector(`[data-tab="${name}"]`).classList.add('active');
  document.getElementById(`tab-${name}`).classList.add('active');
}

// Auto-detect retenue from MF
const mfInput = document.getElementById('mf');
const retSel  = document.getElementById('retenue');
if (mfInput && retSel) {
  mfInput.addEventListener('input', () => {
    retSel.value = mfInput.value.trim() !== '' ? '10' : '0';
  });
}
</script>

<?php
$extraScripts = [];
include __DIR__ . '/../modules/layout_footer.php';
?>
