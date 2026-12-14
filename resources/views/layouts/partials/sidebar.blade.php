<nav id="sidebar" class="sidebar js-sidebar">
            <div class="sidebar-content">
                <a class="sidebar-brand" href="{{ route('index') }}">
                    <img class="sidebar-brand-logo" src="{{ asset('img/icons/logo-interactive-light.png') }}" alt="Interactive Market Research" />
                </a>

                <ul class="sidebar-nav">
                    <li class="sidebar-item {{ request()->routeIs('index') ? 'active' : '' }}">
                        <a class="sidebar-link" href="{{ route('index') }}">
                            <i class="bi bi-house align-middle"></i> <span class="align-middle">Dashboard</span>
                        </a>
                    </li>
                    <li class="sidebar-item {{ request()->routeIs('surveys.*') || request()->is('fieldControl*', 'fieldQuality*') ? 'active' : '' }}">
                        <a class="sidebar-link" href="{{ route('surveys.index') }}">
                            <i class="bi bi-folder align-middle"></i>
                            <span class="align-middle">Ricerche</span>
                        </a>
                    </li>

                    <li class="sidebar-item {{ request()->routeIs('campionamento', 'campionamento.*') ? 'active' : '' }}">
                        <a class="sidebar-link" href="{{ route('campionamento') }}">
                            <i class="bi bi-stack align-middle"></i>
                            <span class="align-middle">Campionamento</span>
                        </a>
                    </li>


                    <li class="sidebar-header">Tools</li>
                    <li class="sidebar-item {{ request()->routeIs('abilita.uid', 'abilita.uid.*') ? 'active' : '' }}">
                        <a class="sidebar-link" href="{{ route('abilita.uid') }}">
                            <i class="bi bi-check2-square align-middle"></i> <span class="align-middle">Abilita UID</span>
                        </a>
                    </li>
                    <li class="sidebar-item {{ request()->routeIs('autotest.*') ? 'active' : '' }}">
                        <a class="sidebar-link" href="{{ route('autotest.index') }}">
                            <i class="bi bi-hourglass-split align-middle"></i> <span class="align-middle">Autotest</span>
                        </a>
                    </li>
                    <li class="sidebar-item {{ request()->routeIs('concept.*') ? 'active' : '' }}">
                        <a class="sidebar-link" href="{{ route('concept.index') }}">
                            <i class="bi bi-boxes align-middle"></i> <span class="align-middle">Concept Tool</span>
                        </a>
                    </li>
                    <li class="sidebar-item {{ request()->routeIs('primisSettings.*') ? 'active' : '' }}">
                        <a class="sidebar-link" href="{{ route('primisSettings.index') }}">
                            <i class="bi bi-sliders align-middle"></i> <span class="align-middle">Primis Settings</span>
                        </a>
                    </li>
                    <li class="sidebar-item">
                        <a class="sidebar-link" href="http://mailer.interactive-mr.com/admin/mailer.php" target="_blank">
                            <i class="bi bi-envelope align-middle"></i> <span class="align-middle">MAILER</span>
                        </a>
                    </li>

                    <li class="sidebar-header">Panel</li>
                    <li class="sidebar-item {{ request()->routeIs('panelUsers.*', 'user.*') ? 'active' : '' }}">
                        <a class="sidebar-link" href="{{ route('panelUsers.index') }}">
                            <i class="bi bi-people align-middle"></i> <span class="align-middle">Gestione Utenti</span>
                        </a>
                    </li>
                    <li class="sidebar-item {{ request()->routeIs('panelQuality.*') ? 'active' : '' }}">
                        <a class="sidebar-link" href="{{ route('panelQuality.index') }}">
                            <i class="bi bi-shield-check align-middle"></i>
                            <span class="align-middle">Controllo qualità</span>
                        </a>
                    </li>
                    <li class="sidebar-item {{ request()->routeIs('premi.panel', 'premi.panel.*') ? 'active' : '' }}">
                        <a class="sidebar-link" href="{{ route('premi.panel') }}">
                            <i class="bi bi-gift align-middle"></i>
                            <span class="align-middle">Premi</span>
                        </a>
                    </li>
                    <li class="sidebar-item {{ request()->routeIs('recruitment.*') ? 'active' : '' }}">
                        <a class="sidebar-link" href="{{ route('recruitment.index') }}">
                            <i class="bi bi-headset align-middle"></i>
                            <span class="align-middle">Reclutamento</span>
                        </a>
                    </li>

                <li class="sidebar-item {{ request()->routeIs('tickets.*') ? 'active' : '' }}">
                    <a class="sidebar-link" href="{{ route('tickets.index') }}">
                        <i class="bi bi-chat-dots align-middle"></i>
                        <span class="align-middle">Tickets</span>
                    </a>
                </li>

<li class="sidebar-item {{ request()->routeIs('referral.*') ? 'active' : '' }}">
    <a class="sidebar-link" href="{{ route('referral.index') }}">
        <i class="bi bi-person-plus align-middle"></i>
        <span class="align-middle">Invita un amico</span>
    </a>
</li>

                    <li class="sidebar-item {{ request()->routeIs('panelbook.*') ? 'active' : '' }}">
                        <a class="sidebar-link" href="{{ route('panelbook.index') }}">
                            <i class="bi bi-journal-text align-middle"></i> <span class="align-middle">Panelbook</span>
                        </a>
                    </li>
                    <li class="sidebar-item {{ request()->routeIs('panelCosti.*') ? 'active' : '' }}">
                        <a class="sidebar-link" href="{{ route('panelCosti.index') }}">
                            <i class="bi bi-coin align-middle"></i> <span class="align-middle">Costi</span>
                        </a>
                    </li>

                    <li class="sidebar-header">Partnership</li>
                    <li class="sidebar-item {{ request()->routeIs('cintExchange.*') ? 'active' : '' }}">
                        <a class="sidebar-link" href="{{ route('cintExchange.index') }}">
                            <i class="bi bi-arrow-left-right align-middle"></i> <span class="align-middle">Cint Exchange</span>
                        </a>
                    </li>

                </ul>
            </div>
        </nav>
