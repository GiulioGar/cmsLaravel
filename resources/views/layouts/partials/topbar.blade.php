 <nav class="navbar navbar-expand navbar-light navbar-bg">
                <div class="navbar-heading-group d-flex align-items-center">
                    <a class="sidebar-toggle js-sidebar-toggle">
                        <i class="hamburger align-self-center"></i>
                    </a>
                    <div class="navbar-page-heading">
                        <h1 class="navbar-page-title">Gestionale</h1>
                        @hasSection('page-subtitle')
                            <div class="navbar-page-subtitle">@yield('page-subtitle')</div>
                        @endif
                    </div>
                </div>

                <div class="navbar-collapse collapse">
                    <ul class="navbar-nav navbar-align">

            <li class="nav-item d-flex align-items-center">
                <div class="navbar-today-pill">
                    <i class="align-middle" data-feather="calendar"></i>
                    <span>{{ ucfirst(\Illuminate\Support\Carbon::now()->locale('it')->translatedFormat('l, d M Y')) }}</span>
                </div>
            </li>

            <li class="nav-item d-none d-sm-flex align-items-center">
                <div class="navbar-vr"></div>
            </li>

@include('partials.topbarNotifications')

            <li class="nav-item dropdown">
                <a class="nav-icon dropdown-toggle d-inline-block d-sm-none"
                href="#"
                id="userDropdownMobile"
                role="button"
                data-bs-toggle="dropdown"
                aria-expanded="false">
                    <i class="align-middle" data-feather="settings"></i>
                </a>

                <a class="nav-link dropdown-toggle d-none d-sm-flex align-items-center"
                href="#"
                id="userDropdown"
                role="button"
                data-bs-toggle="dropdown"
                aria-expanded="false">
                    @php
                        $userNameParts = explode('.', session('user_name', 'Utente'));
                        $userInitials = strtoupper(collect($userNameParts)->map(fn($p) => mb_substr($p, 0, 1))->implode(''));
                    @endphp
                    <span class="navbar-user-avatar">{{ $userInitials ?: 'U' }}</span>
                    <span class="text-dark">Ciao {{ session('user_name', 'Utente') }}</span>
                </a>

                <ul class="dropdown-menu dropdown-menu-end" id="userDropdownMenu" aria-labelledby="userDropdown">
                    <li>
                        <a class="dropdown-item" href="{{ route('logout') }}">Log out</a>
                    </li>
                </ul>
            </li>
                    </ul>
                </div>
            </nav>
