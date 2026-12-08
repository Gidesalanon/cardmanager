<?php

namespace App\Support;

use App\Models\Eleve;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\PngWriter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Création et renouvellement des QR codes des élèves (un seul endroit pour les 4 écrans
 * de création : admin, école, import admin, import école, et pour les 2 modifications).
 *
 * Chaque QR reçoit un nom de fichier UNIQUE (uuid) : deux élèves ne partagent jamais
 * un fichier, même sans matricule ou avec le même nom dans deux écoles.
 */
class EleveQr
{
    /** Texte inscrit dans le QR (format inchangé depuis le début). */
    public static function contenu(?string $nom, ?string $prenom, ?string $matricule): string
    {
        return 'Nom: ' . $nom . "\nPrenom: " . $prenom . "\nEducMaster: " . ($matricule ?? '');
    }

    /** Écrit un nouveau fichier QR et renvoie son chemin (relatif au disque « public »). */
    public static function creer(string $contenu): string
    {
        $chemin = 'eleves/qrcodes/qr_' . Str::uuid() . '.png';
        $complet = storage_path('app/public/' . $chemin);

        if (!file_exists(dirname($complet))) {
            mkdir(dirname($complet), 0755, true);
        }

        (new PngWriter())->write(new QrCode($contenu))->saveToFile($complet);

        return $chemin;
    }

    /**
     * Après modification du nom, des prénoms ou du matricule : écrit un NOUVEAU fichier,
     * le rattache à l'élève, puis supprime l'ancien seulement si plus personne ne l'utilise.
     */
    public static function regenerer(Eleve $eleve): string
    {
        $ancien  = $eleve->qr_code;
        $nouveau = self::creer(self::contenu($eleve->nom, $eleve->prenom, $eleve->matricule_edumaster));

        $eleve->forceFill(['qr_code' => $nouveau])->save();

        self::supprimerSiOrphelin($ancien, $eleve->id);

        return $nouveau;
    }

    /** Supprime un fichier QR uniquement s'il n'est référencé par aucun autre élève. */
    public static function supprimerSiOrphelin(?string $chemin, int $sauf): void
    {
        if (!$chemin) {
            return;
        }
        $encoreUtilise = Eleve::where('qr_code', $chemin)->where('id', '!=', $sauf)->exists();
        if (!$encoreUtilise && Storage::disk('public')->exists($chemin)) {
            Storage::disk('public')->delete($chemin);
        }
    }
}
