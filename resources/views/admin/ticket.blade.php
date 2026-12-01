@extends('layouts.app')
@section('title', 'Ticket de caisse')
@section('content')
<section class="tab-panel">
    @include('partials.settings-tabs')

    @if (!$tdp)
        <p class="hint">Aucune tête de pont sélectionnée.</p>
    @else
        <form method="post" action="{{ route('admin.ticket.update') }}" class="ticket-settings">
            @csrf @method('PUT')
            <p class="hint" style="margin:0 0 12px">Réglage de la tête de pont <strong>{{ $tdp->label() }}</strong>.</p>

            <label class="ticket-toggle">
                <input type="checkbox" name="ticket_auto" value="1" @checked(old('ticket_auto', $tdp->ticket_auto))>
                <span class="ticket-toggle-text">
                    <strong>Imprimer le ticket automatiquement après chaque validation</strong>
                    <span class="hint" style="margin:0">Ticket POS 80 mm. Décochez pour ne plus l'imprimer : le bouton « Ticket » reste disponible sur chaque opération validée pour une impression à la demande.</span>
                </span>
            </label>

            <div class="field" style="margin-top:14px;max-width:520px">
                <label for="ticketPied">Message en bas du ticket (facultatif)</label>
                <input id="ticketPied" name="ticket_pied" type="text" maxlength="160" placeholder="Ex. Merci de votre confiance · Service client : 70 00 00 00" value="{{ old('ticket_pied', $tdp->ticket_pied) }}">
            </div>

            @php
                $mp = $tdp->ticketMiseEnPage();
                $logoUrl = \App\Support\Societe::logoUrl();
            @endphp
            <div class="ticket-mep">
                <div class="ticket-mep-reglages">
                    <h3 style="margin:0 0 4px">Mise en page du ticket</h3>
                    <p class="hint" style="margin:0 0 10px">
                        @if ($logoUrl)
                            Logo et nom de la société :
                            @if (auth()->user()->isAdmin())
                                <a href="{{ route('admin.societe') }}">Paramètres › Société</a>
                            @else
                                réglés par l'administrateur.
                            @endif
                        @else
                            Aucun logo pour l'instant :
                            @if (auth()->user()->isAdmin())
                                <a href="{{ route('admin.societe') }}">ajouter le logo de la société</a>
                            @else
                                l'administrateur peut l'ajouter.
                            @endif
                        @endif
                    </p>

                    <input type="hidden" name="mp_present" value="1">
                    <label class="ticket-check">
                        <input type="checkbox" name="mp_logo" value="1" @checked(old('mp_logo', $mp['logo']))> Imprimer le logo en haut du ticket
                        @unless ($logoUrl) <span class="hint" style="margin:0">(dès qu'un logo sera ajouté)</span> @endunless
                    </label>
                    <div class="field" style="max-width:260px;margin:6px 0 10px">
                        <label for="mpLogoTaille">Taille du logo</label>
                        <select id="mpLogoTaille" name="mp_logo_taille">
                            @foreach ([30 => 'Petit (30 % de la largeur)', 45 => 'Moyen-petit (45 %)', 60 => 'Moyen (60 %)', 80 => 'Grand (80 %)', 100 => 'Toute la largeur'] as $v => $l)
                                <option value="{{ $v }}" @selected((int) old('mp_logo_taille', $mp['logo_taille']) === $v)>{{ $l }}</option>
                            @endforeach
                        </select>
                    </div>

                    <div class="field" style="max-width:420px;margin-bottom:10px">
                        <label for="mpEntete">Lignes d'en-tête (adresse, téléphone… 4 lignes au plus)</label>
                        <textarea id="mpEntete" name="mp_entete" rows="3" maxlength="300" placeholder="Ex. Marché de Médine, Bamako&#10;Tél. 70 00 00 00">{{ old('mp_entete', $mp['entete']) }}</textarea>
                    </div>

                    <div class="field" style="max-width:260px;margin-bottom:10px">
                        <label for="mpMontant">Taille du montant</label>
                        <select id="mpMontant" name="mp_montant">
                            <option value="grand" @selected(old('mp_montant', $mp['montant']) === 'grand')>Grand (bien visible)</option>
                            <option value="normal" @selected(old('mp_montant', $mp['montant']) === 'normal')>Normal (ticket plus court)</option>
                        </select>
                    </div>

                    <strong style="display:block;margin:4px 0 6px;font-size:14px">Lignes imprimées</strong>
                    <div class="ticket-mep-lignes">
                        @foreach (\App\Models\TeteDePont::TICKET_LIGNES as $cle => $libelle)
                            <label class="ticket-check"><input type="checkbox" name="mp_{{ $cle }}" value="1" @checked(old('mp_' . $cle, $mp[$cle]))> {{ $libelle }}</label>
                        @endforeach
                    </div>
                    <p class="hint" style="margin:8px 0 0">Le type d'opération, le PDV, le montant et le statut sont toujours imprimés.</p>
                </div>
                <div class="ticket-mep-apercu">
                    <strong style="font-size:13px">Aperçu (ticket d'essai, après enregistrement)</strong>
                    <iframe src="{{ route('admin.ticket.test', ['apercu' => 1]) }}" title="Aperçu du ticket" loading="lazy"></iframe>
                </div>
            </div>

            <div class="ticket-agent" id="ticketAgent" data-state="checking">
                <div class="ticket-agent-head">
                    <strong>Impression directe (agent « Caisse UV Print »)</strong>
                    <span class="ticket-agent-badge" id="ticketAgentBadge">Recherche de l'agent…</span>
                </div>
                <p class="hint" id="ticketAgentInfo" style="margin:6px 0 0">
                    Installé sur le poste de caisse, l'agent imprime les tickets <strong>sans fenêtre d'impression</strong>, coupe le papier et peut ouvrir le tiroir-caisse.
                    Sans agent, la caisse utilise l'impression du navigateur.
                </p>
                <div class="ticket-agent-fields">
                    <div class="field">
                        <label for="ticketLargeur">Largeur du papier</label>
                        <select id="ticketLargeur" name="ticket_largeur">
                            @foreach ([48 => '80 mm — 48 caractères (standard)', 42 => '80 mm — 42 caractères', 32 => '58 mm — 32 caractères'] as $v => $l)
                                <option value="{{ $v }}" @selected((int) old('ticket_largeur', $tdp->ticket_largeur ?? 48) === $v)>{{ $l }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field">
                        <label for="ticketCopies">Nombre d'impressions par ticket</label>
                        <select id="ticketCopies" name="ticket_copies">
                            @foreach ([1 => '1 exemplaire', 2 => '2 exemplaires (client + caisse)', 3 => '3 exemplaires'] as $v => $l)
                                <option value="{{ $v }}" @selected((int) old('ticket_copies', $tdp->ticket_copies ?? 1) === $v)>{{ $l }}</option>
                            @endforeach
                        </select>
                    </div>
                    <label class="ticket-check">
                        <input type="checkbox" name="ticket_tiroir" value="1" @checked(old('ticket_tiroir', $tdp->ticket_tiroir))>
                        Ouvrir le tiroir-caisse à chaque ticket
                    </label>
                </div>
                @if ($agentExe)
                    <p style="margin:10px 0 0">
                        <a class="btn btn-sm" href="{{ $agentExe }}" download>⬇ Télécharger l'agent pour Windows</a>
                        <span class="hint">À installer une fois sur chaque poste de caisse : double-cliquez sur le fichier téléchargé.</span>
                    </p>
                @endif
            </div>

            <div class="form-actions">
                <button type="submit" class="btn btn-primary btn-sm">Enregistrer</button>
                <a class="btn btn-sm" id="ticketTestBtn" href="{{ route('admin.ticket.test') }}" target="_blank" rel="noopener">Imprimer un ticket d'essai</a>
            </div>

            <div class="ticket-help">
                <strong>Réglage de l'imprimante ticket</strong>
                <ul>
                    <li><strong>Avec l'agent</strong> : installez le pilote Windows de l'imprimante ticket, puis choisissez-la par un clic droit sur l'icône orange de l'agent (près de l'horloge). Au premier ticket, le navigateur peut demander d'autoriser l'accès aux appareils du réseau local : répondez « Autoriser ».</li>
                    <li><strong>Sans l'agent</strong> : dans la fenêtre d'impression, choisissez l'imprimante ticket (80 mm), marges « Aucune », échelle 100 %, et décochez « En-têtes et pieds de page ». Pour éviter la fenêtre, lancez Chrome avec l'option <code>--kiosk-printing</code> et faites de l'imprimante ticket l'imprimante par défaut.</li>
                </ul>
            </div>
        </form>
    @endif
</section>
<style>
    .ticket-mep { display:flex; flex-wrap:wrap; gap:20px; margin:18px 0 6px; padding:14px 0; border-top:1px solid var(--border); border-bottom:1px solid var(--border); }
    .ticket-mep-reglages { flex:1 1 320px; min-width:0; }
    .ticket-mep-lignes { display:grid; grid-template-columns:repeat(auto-fill, minmax(230px, 1fr)); gap:4px 12px; }
    .ticket-mep-apercu { flex:0 0 330px; display:flex; flex-direction:column; gap:6px; }
    .ticket-mep-apercu iframe { width:330px; height:640px; border:1px solid var(--border); border-radius:var(--radius-sm); background:#eee; }
    @media (max-width: 760px) { .ticket-mep-apercu, .ticket-mep-apercu iframe { flex-basis:auto; width:100%; } }
</style>
@if ($tdp)
<script src="{{ asset('js/ticket-print.js') }}?v=1"></script>
<script>
(function () {
  var box = document.getElementById('ticketAgent');
  var badge = document.getElementById('ticketAgentBadge');
  var info = document.getElementById('ticketAgentInfo');
  var btn = document.getElementById('ticketTestBtn');
  if (!window.CaisseTicket || !window.fetch) return;

  CaisseTicket.status(true).then(function (st) {
    box.dataset.state = st.ok ? 'on' : 'off';
    if (st.ok) {
      badge.textContent = '✓ Agent détecté sur ce poste';
      info.textContent = 'Les tickets de ce poste s\'impriment directement sur « ' + (st.info.printer || 'aucune imprimante') +
        ' » (agent ' + st.info.version + ', poste ' + st.info.poste + '). Pour changer d\'imprimante : clic droit sur l\'icône de l\'agent près de l\'horloge.';
    } else {
      badge.textContent = 'Agent non détecté sur ce poste';
    }
  });

  btn.addEventListener('click', function (e) {
    e.preventDefault();
    CaisseTicket.print(btn.href);
  });
})();
</script>
@endif
@endsection
