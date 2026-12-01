<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Support\Caisse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\Hash;

class AccountController extends Controller
{
    public function edit()
    {
        return view('account.password');
    }

    /** Paramètres › Mon menu : choix des onglets affichés dans le menu de l'utilisateur. */
    public function simplifier(Request $request)
    {
        $user = $request->user();
        return view('account.simplifier', [
            'onglets'  => Caisse::tabsForRole($user->role),
            'visibles' => $user->ongletsVisibles(),
            'accueil'  => $user->routeAccueil(),
        ]);
    }

    public function updateSimplifier(Request $request)
    {
        $user = $request->user();
        $onglets = Caisse::tabsForRole($user->role);
        $data = $request->validate([
            'onglets'   => ['required', 'array', 'min:1'],
            'onglets.*' => ['string', Rule::in($onglets)],
        ], [
            'onglets.required' => 'Gardez au moins un onglet affiché.',
            'onglets.min'      => 'Gardez au moins un onglet affiché.',
        ]);
        $masques = array_values(array_diff($onglets, $data['onglets']));
        $user->update(['onglets_masques' => $masques ?: null]);
        return redirect()->route('account.simplifier')->with('success', $masques
            ? count($masques) . ' onglet(s) masqué(s) dans votre menu.'
            : 'Tous les onglets sont affichés.');
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'password'         => ['required', 'string', 'min:8', 'confirmed'],
        ], [
            'password.min'       => 'Le nouveau mot de passe doit contenir au moins 8 caractères.',
            'password.confirmed' => 'La confirmation ne correspond pas au nouveau mot de passe.',
        ]);
        $user = $request->user();
        if (!Hash::check($data['current_password'], $user->password)) {
            return back()->withErrors(['current_password' => 'Mot de passe actuel incorrect.']);
        }
        $user->update(['password' => $data['password']]);
        AuditLog::record($user, 'auth.password_change', 'user', $user->id, 'Changement de mot de passe');
        return redirect()->route('home')->with('success', 'Mot de passe modifié.');
    }
}
