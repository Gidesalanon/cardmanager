<?php

namespace App\Console\Commands;

use App\Models\Eleve;
use App\Support\EleveQr;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\PngWriter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Contrôle (et, sur demande explicite, répare) les QR codes des élèves déjà enregistrés.
 *
 * Sans option : LECTURE SEULE, aucun fichier ni aucune ligne n'est modifié.
 * Avec --appliquer : seuls les QR manquants, partagés ou périmés sont renouvelés.
 * Un QR correct et non partagé n'est jamais touché.
 */
class RegenererQrEleves extends Command
{
    protected $signature = 'eleves:regenerer-qr
        {--appliquer : Renouvelle réellement les QR en défaut (sans cette option, simple contrôle)}
        {--ecole= : Limiter à une école (identifiant)}
        {--limite= : Nombre maximum de QR à renouveler avec --appliquer (essai progressif)}';

    protected $description = 'Contrôle les QR codes des élèves (manquants, partagés, périmés) ; les renouvelle avec --appliquer';

    public function handle(): int
    {
        $appliquer = (bool) $this->option('appliquer');
        $ecoleId   = $this->option('ecole') !== null ? (int) $this->option('ecole') : null;
        $limite    = $this->option('limite') !== null ? max(1, (int) $this->option('limite')) : null;
        $disque    = Storage::disk('public');

        // Fichiers utilisés par plus d'un élève (calculé sur TOUTE la base, pas seulement l'école filtrée)
        $partages = Eleve::select('qr_code')
            ->whereNotNull('qr_code')->where('qr_code', '!=', '')
            ->groupBy('qr_code')->havingRaw('COUNT(*) > 1')
            ->pluck('qr_code')->flip()->all();

        $categories = ['manquant' => [], 'partage' => [], 'perime' => []];
        $total = 0;
        $ok = 0;

        $requete = Eleve::query()->orderBy('id');
        if ($ecoleId) {
            $requete->where('ecole_id', $ecoleId);
        }

        $requete->chunkById(200, function ($eleves) use (&$categories, &$total, &$ok, $partages, $disque) {
            foreach ($eleves as $e) {
                $total++;
                $chemin = $e->qr_code;

                if (!$chemin || !$disque->exists($chemin)) {
                    $categories['manquant'][] = $e->id;
                } elseif (isset($partages[$chemin])) {
                    $categories['partage'][] = $e->id;
                } elseif (!$this->contenuCorrespond($e, $disque->get($chemin))) {
                    $categories['perime'][] = $e->id;
                } else {
                    $ok++;
                }
            }
        });

        $this->info("Élèves contrôlés : {$total}" . ($ecoleId ? " (école {$ecoleId})" : ''));
        $this->line("  QR corrects (non touchés)        : {$ok}");
        $this->line('  QR manquants (fichier absent)    : ' . count($categories['manquant']));
        $this->line('  QR partagés entre plusieurs élèves : ' . count($categories['partage']));
        $this->line('  QR périmés (contenu ≠ nom actuel) : ' . count($categories['perime']));

        $aRenouveler = array_merge($categories['manquant'], $categories['partage'], $categories['perime']);
        sort($aRenouveler);

        if (!$aRenouveler) {
            $this->info('Rien à corriger.');
            return self::SUCCESS;
        }

        $exemples = array_slice($aRenouveler, 0, 15);
        $this->line('Premiers identifiants concernés : ' . implode(', ', $exemples) . (count($aRenouveler) > 15 ? ' …' : ''));

        if (!$appliquer) {
            $this->warn('Mode contrôle : rien n\'a été modifié. Ajoutez --appliquer pour renouveler ces QR.');
            return self::SUCCESS;
        }

        if ($limite) {
            $aRenouveler = array_slice($aRenouveler, 0, $limite);
        }

        if (!$this->confirm('Renouveler ' . count($aRenouveler) . ' QR code(s) ? Les QR corrects ne seront pas touchés.')) {
            $this->warn('Annulé, rien n\'a été modifié.');
            return self::SUCCESS;
        }

        $faits = 0;
        $erreurs = 0;
        foreach (array_chunk($aRenouveler, 100) as $lot) {
            foreach (Eleve::whereIn('id', $lot)->get() as $e) {
                try {
                    DB::transaction(fn () => EleveQr::regenerer($e));
                    $faits++;
                } catch (\Throwable $t) {
                    $erreurs++;
                    $this->error("Élève {$e->id} : " . $t->getMessage());
                }
            }
        }

        $this->info("QR renouvelés : {$faits}" . ($erreurs ? " ; erreurs : {$erreurs}" : ''));

        return $erreurs ? self::FAILURE : self::SUCCESS;
    }

    /** Compare le fichier existant au QR que l'on générerait aujourd'hui pour cet élève. */
    private function contenuCorrespond(Eleve $e, string $octetsFichier): bool
    {
        $attendu = (new PngWriter())
            ->write(new QrCode(EleveQr::contenu($e->nom, $e->prenom, $e->matricule_edumaster)))
            ->getString();

        return hash_equals($attendu, $octetsFichier);
    }
}
