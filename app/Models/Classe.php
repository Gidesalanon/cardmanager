<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Classe extends Model
{
    protected $fillable = [
        'section_id',
        'serie_id',
        'nom',
    ];

    public function section()
    {
        return $this->belongsTo(Section::class);
    }

    public function serie()
    {
        return $this->belongsTo(Serie::class);
    }

    public function partitions()
    {
        return $this->hasMany(Partition::class);
    }

    public function eleves()
    {
        return $this->hasMany(\App\Models\Eleve::class);
    }

    /**
     * Le numéro de table n'est imprimé sur la carte que pour les classes d'examen :
     * CM2 (CEP), 3e (BEPC, quelle que soit la ligne de série), 1ère (toutes séries
     * SAUF A, B, C, D) et Terminale (toutes séries). Autre classe : jamais.
     * N'agit que sur l'affichage de la carte (ni stockage, ni import).
     */
    public function afficheNumeroTable(): bool
    {
        $nom = mb_strtolower(trim((string) $this->nom));

        if ($nom === 'cm2') {
            return true;
        }

        if (in_array($nom, ['3e', '3eme', '3ème'], true)) {
            return true;
        }

        if (in_array($nom, ['tle', 'terminale'], true)) {
            return true;
        }

        if (in_array($nom, ['1ère', '1ere', '1re'], true)) {
            $serie = mb_strtoupper(trim((string) optional($this->serie)->nom));

            return !in_array($serie, ['A', 'B', 'C', 'D'], true);
        }

        return false;
    }

    /**
     * Retrouve la classe exacte (niveau + série) à partir de l'id choisi dans la liste
     * et du nom de série éventuel. Sans série, l'id reçu est conservé.
     */
    public static function resolveId($classeId, ?string $serieNom = null): int
    {
        $classe = static::findOrFail($classeId);

        if (empty($serieNom)) {
            return $classe->id;
        }

        $serie = Serie::where('nom', $serieNom)->first();

        if (!$serie) {
            return $classe->id;
        }

        $resolved = static::where('nom', $classe->nom)
            ->where('section_id', $classe->section_id)
            ->where('serie_id', $serie->id)
            ->value('id');

        return $resolved ?? $classe->id;
    }
}
