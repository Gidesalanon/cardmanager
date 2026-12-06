<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Renomme les deux classes de la maternelle : PS -> "Maternelle 1", GS -> "Maternelle 2".
 * Idempotente : ne touche que les lignes (section maternelle, sans serie) qui portent
 * encore l'ancien nom, et ne cree aucun doublon. Les identifiants ne changent pas,
 * donc aucun eleve n'est detache de sa classe.
 */
return new class extends Migration
{
    private array $noms = ['PS' => 'Maternelle 1', 'GS' => 'Maternelle 2'];

    public function up(): void
    {
        $this->renommer($this->noms);
    }

    public function down(): void
    {
        $this->renommer(array_flip($this->noms));
    }

    private function renommer(array $table): void
    {
        $sectionId = DB::table('sections')->where('nom', 'maternelle')->value('id');
        if (!$sectionId) {
            return;
        }

        foreach ($table as $ancien => $nouveau) {
            $existeDeja = DB::table('classes')
                ->where('section_id', $sectionId)->whereNull('serie_id')
                ->where('nom', $nouveau)->exists();
            if ($existeDeja) {
                continue;
            }
            DB::table('classes')
                ->where('section_id', $sectionId)->whereNull('serie_id')
                ->where('nom', $ancien)
                ->update(['nom' => $nouveau]);
        }
    }
};
