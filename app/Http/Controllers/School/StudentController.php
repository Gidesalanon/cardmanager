<?php

namespace App\Http\Controllers\School;
use Barryvdh\DomPDF\Facade\Pdf;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Eleve;
use App\Models\Classe;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\PngWriter;
use App\Models\SchoolYear; 
class StudentController extends Controller
{
    /**
     * Un compte école ne peut agir que sur les élèves de SON école.
     * Sans cette vérification, n'importe quel identifiant d'élève était accepté.
     */
    private function authorizeEleve(Eleve $eleve): void
    {
        abort_unless(
            optional(auth()->user()->ecole)->id === $eleve->ecole_id,
            403
        );
    }

    // public function index(Request $request)
    // {
    //     $selectedClasse = $request->classe_id ?? null;
    //     $activeYear = \App\Models\SchoolYear::where('is_active', 1)->first();

    //     $query = Eleve::query()->where('ecole_id', auth()->user()->ecole->id);

    //     if ($selectedClasse) {
    //         $query->where('classe_id', $selectedClasse);
    //     }

    //     $eleves = $query->orderBy('nom')->get();

    //     $allClasses = Classe::orderBy('nom')->get();

    //     $classes = $allClasses
    //         ->groupBy(function ($classe) {
    //             if (preg_match('/(2nde|1ère|Tle|Maternelle)/i', $classe->nom)) {
    //                 return $classe->nom;
    //             }
    //             return preg_replace('/\s+.*/', '', $classe->nom);
    //         })
    //         ->map(fn($group) => $group->first())
    //         ->values();

    //     return view('school.eleves.index', compact(
    //         'eleves',
    //         'classes',
    //         'selectedClasse',
    //         'activeYear'
    //     ));
    // }

    public function index(Request $request)
    {
        $selectedClasse = $request->classe_id ?? null;
        $activeYear = \App\Models\SchoolYear::where('is_active', 1)->first();

        $user = auth()->user();
        $ecoleId = optional($user->ecole)->id;

        // Si pas d'école → liste vide
        if (!$ecoleId) {
            return view('school.eleves.index', [
                'eleves' => collect(), // collection vide
                'classes' => collect(),
                'selectedClasse' => $selectedClasse,
                'activeYear' => $activeYear
            ]);
        }

        $query = Eleve::query()->where('ecole_id', $ecoleId);

        if ($selectedClasse) {
            $query->where('classe_id', $selectedClasse);
        }

        $eleves = $query->orderBy('nom')->get();

        $allClasses = Classe::orderBy('nom')->get();

        $classes = $allClasses
            ->groupBy(function ($classe) {
                if (preg_match('/(2nde|1ère|Tle|Maternelle)/i', $classe->nom)) {
                    return $classe->nom;
                }
                return preg_replace('/\s+.*/', '', $classe->nom);
            })
            ->map(fn($group) => $group->first())
            ->values();

        return view('school.eleves.index', compact(
            'eleves',
            'classes',
            'selectedClasse',
            'activeYear'
        ));
    } //end index

    public function create()
    {
        $allClasses = Classe::orderBy('nom')->get();

        $classes = $allClasses
            ->groupBy(function ($classe) {

                if (preg_match('/(2nde|1ère|Tle|Maternelle)/i', $classe->nom)) {
                    return $classe->nom;
                }

                return preg_replace('/\s+.*/', '', $classe->nom);
            })
            ->map(fn($group) => $group->first())
            ->values();

        return view('school.eleves.create', compact('classes'));
    }


   public function store(Request $request)
{
    $user  = \Illuminate\Support\Facades\Auth::user();
    $ecole = $user->ecole;

    if (!$ecole) {
        return redirect()
            ->route('school.students.index')
            ->with('error', "Votre compte n'est rattaché à aucune école. Contactez l'administrateur pour faire le lien avec votre école.");
    }

    $validated = $request->validate([
        'classe_id'           => 'required|exists:classes,id',
        'serie'               => 'nullable|string|exists:series,nom',
        'division'            => 'nullable|string|max:12',
        'nom'                 => 'required|string|max:255',
        'prenom'              => 'required|string|max:255',
        'sexe'                => 'required|in:M,F',
        'date_naissance'      => 'required|date|after_or_equal:1900-01-01|before_or_equal:today',
        'lieu_naissance'      => 'required|string|max:255',
        'telephone_tuteur'    => 'required|string|max:20',
        'photo'               => 'required|image|max:2048',
        'matricule_edumaster' => 'nullable|string|unique:eleves,matricule_edumaster',
    ]);

    $photoPath = $request->file('photo')->store('eleves/photos', 'public');

    $qrContent  = 'Nom: ' . $validated['nom'] . "\nPrenom: " . $validated['prenom'] . "\nEducMaster: " . ($validated['matricule_edumaster'] ?? '');
    $qrSlug     = Str::slug($validated['matricule_edumaster'] ?? $validated['nom'] . '_' . time());
    $qrCodePath = 'eleves/qrcodes/' . $qrSlug . '.png';
    $qrFullPath = storage_path('app/public/' . $qrCodePath);

    if (!file_exists(dirname($qrFullPath))) {
        mkdir(dirname($qrFullPath), 0755, true);
    }

    $writer = new PngWriter();
    $writer->write(new QrCode($qrContent))->saveToFile($qrFullPath);

    Eleve::create([
        'ecole_id'            => $ecole->id,
        'classe_id'           => Classe::resolveId($validated['classe_id'], $validated['serie'] ?? null),
        'division'            => $validated['division'] ?? null,
        'nom'                 => $validated['nom'],
        'prenom'              => $validated['prenom'],
        'sexe'                => $validated['sexe'],
        'date_naissance'      => $validated['date_naissance'],
        'lieu_naissance'      => $validated['lieu_naissance'],
        'telephone_tuteur'    => $validated['telephone_tuteur'],
        'photo'               => $photoPath,
        'matricule_edumaster' => $validated['matricule_edumaster'] ?? null,
        'qr_code'             => $qrCodePath,
    ]);

    return redirect()
        ->route('school.students.index')
        ->with('success', 'Élève enregistré avec succès.');
}

public function update(Request $request, Eleve $eleve)
{
    $this->authorizeEleve($eleve);

    $validated = $request->validate([
        'classe_id'           => 'required|exists:classes,id',
        'serie'               => 'nullable|string|exists:series,nom',
        'nom'                 => 'required|string|max:255',
        'prenom'              => 'required|string|max:255',
        'sexe'                => 'required|in:M,F',
        'date_naissance'      => 'nullable|date|after_or_equal:1900-01-01|before_or_equal:today',
        'lieu_naissance'      => 'nullable|string|max:255',
        'telephone_tuteur'    => 'required|string|max:20',
        'photo'               => 'nullable|image|max:2048',
        'matricule_edumaster' => 'nullable|string|unique:eleves,matricule_edumaster,' . $eleve->id,
        'division'            => 'nullable|string|max:12',
    ]);

    $validated['classe_id'] = Classe::resolveId($validated['classe_id'], $validated['serie'] ?? null);
    unset($validated['serie']);

    if ($request->hasFile('photo')) {
        if ($eleve->photo && Storage::disk('public')->exists($eleve->photo)) {
            Storage::disk('public')->delete($eleve->photo);
        }
        $validated['photo'] = $request->file('photo')->store('eleves/photos', 'public');
    }

    $eleve->update($validated);

    return redirect()
        ->route('school.students.index')
        ->with('success', 'Élève modifié avec succès.');
}

    public function show(Eleve $eleve)
    {
        // Pas de fiche dédiée : on renvoie vers la modification (qui contrôle déjà l'appartenance à l'école)
        return redirect()->route('school.students.edit', $eleve);
    }

    public function edit(Eleve $eleve)
    {
        $this->authorizeEleve($eleve);

        $eleve->load('classe.serie');

        // Un niveau = une seule ligne (6e, 5e... existent en base avec 1 ligne par série,
        // comme dans create() : sinon le menu afficherait 9 fois "6e" sans distinction).
        $classes = Classe::orderBy('nom')->get()
            ->groupBy(function ($classe) {
                if (preg_match('/(2nde|1ère|Tle|Maternelle)/i', $classe->nom)) {
                    return $classe->nom;
                }
                return preg_replace('/\s+.*/', '', $classe->nom);
            })
            ->map(fn ($group) => $group->first())
            ->values();

        return view('school.eleves.edit', compact('eleve', 'classes'));
    }

    public function destroy(Eleve $eleve)
    {
        $this->authorizeEleve($eleve);

        if ($eleve->photo && Storage::disk('public')->exists($eleve->photo)) {
            Storage::disk('public')->delete($eleve->photo);
        }

        if ($eleve->qr_code && Storage::disk('public')->exists($eleve->qr_code)) {
            Storage::disk('public')->delete($eleve->qr_code);
        }

        $eleve->delete();

        return redirect()
            ->route('school.students.index')
            ->with('success', 'Élève supprimé avec succès.');
    }



        
public function downloadCard($id)
{
    // On récupère l'élève avec sa classe et son école
    $eleve = Eleve::with(['classe'])->findOrFail($id);
    $this->authorizeEleve($eleve);
    
    // On récupère l'année scolaire active
    $activeYear = SchoolYear::where('is_active', 1)->first();

    // On prépare les données pour la vue en les nommant "student" 
    // pour que ton code HTML (que tu as envoyé) fonctionne sans erreur
    $data = [
        'student' => $eleve,
        'activeYear' => $activeYear
    ];

    $pdf = Pdf::loadView('school.eleves.card-pdf', $data);

    // Format ISO Carte (86mm x 55mm)
    $pdf->setPaper([0, 0, 243.78, 155.91], 'portrait');

    return $pdf->stream('Carte_'.$eleve->nom.'.pdf');
}


public function viewCards(Request $request)
{
    $activeYear = SchoolYear::where('is_active', 1)->first();
    
    // On peut filtrer par classe si on veut
    $query = Eleve::with('classe')
        ->where('ecole_id', optional(auth()->user()->ecole)->id);
    if ($request->classe_id) {
        $query->where('classe_id', $request->classe_id);
    }
    
    $eleves = $query->get();

    return view('school.eleves.cards-view', compact('eleves', 'activeYear'));
}

}
