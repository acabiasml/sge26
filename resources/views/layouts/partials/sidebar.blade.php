<div class="sge-sidebar-items">
    <div class="sge-menu-search" hidden>
        <i class="fas fa-search" aria-hidden="true"></i>
        <input type="search" id="sidebarSearch" aria-label="{{ __('navigation.search') }}"
            placeholder="{{ __('navigation.search') }}" autocomplete="off" aria-controls="sidebarResults">
    </div>
    <div id="sidebarResults" hidden></div>
    <div class="sge-search-empty" role="status" hidden>{{ __('navigation.no_results') }}</div>
    <div class="sge-sidebar-links">
        <div class="sidebar-heading">{{ __('navigation.shortcuts') }}</div>
        @foreach ($shortcuts as $shortcut)
            <div class="nav-item {{ $shortcut['active'] ? 'active' : '' }}">
                <a class="nav-link" href="{{ $shortcut['url'] }}" data-menu-terms="{{ $shortcut['keywords'] }}" @if ($shortcut['active']) aria-current="page" @endif>
                    <i class="fas fa-fw fa-{{ $shortcut['icon'] }}" aria-hidden="true"></i>
                    <span>{{ $shortcut['title'] }}</span>
                </a>
            </div>
        @endforeach
        <hr class="sidebar-divider">
        @foreach ($groups as $id => [$label, $icon, $items])
            @continue(empty($items) || (count($items) === 1 && $shortcuts->contains('key', $items[0]['key'])))
            @php $currentGroup = collect($items)->contains('active', true) && ! $shortcuts->contains('active', true); @endphp
            <div class="nav-item {{ $currentGroup ? 'active' : '' }}">
                @if (count($items) > 1)
                    <a class="nav-link collapsed" role="button" id="heading{{ $id }}"
                        href="#collapse{{ $id }}" data-toggle="collapse" data-target="#collapse{{ $id }}"
                        aria-expanded="false" aria-controls="collapse{{ $id }}">
                        <i class="fas fa-fw fa-{{ $icon }}" aria-hidden="true"></i>
                        <span>{{ __($label) }}</span>
                    </a>
                    <div id="collapse{{ $id }}" class="collapse"
                        aria-labelledby="heading{{ $id }}" data-parent="#accordionSidebar">
                        <div class="bg-white collapse-inner rounded">
                            @foreach ($items as $item)
                                <a class="collapse-item {{ $item['active'] ? 'active' : '' }}" href="{{ $item['url'] }}"
                                    data-menu-terms="{{ __($label) }} {{ $item['keywords'] }}" @if ($item['active'] && $currentGroup) aria-current="page" @endif>
                                    <i class="fas fa-{{ $item['icon'] }}" aria-hidden="true"></i>
                                    <span>{{ $item['title'] }}</span>
                                </a>
                            @endforeach
                        </div>
                    </div>
                @else
                    <a class="nav-link" href="{{ $items[0]['url'] }}" data-menu-terms="{{ __($label) }} {{ $items[0]['keywords'] }}"
                        @if ($items[0]['active']) aria-current="page" @endif>
                        <i class="fas fa-fw fa-{{ $items[0]['icon'] }}" aria-hidden="true"></i>
                        <span>{{ $items[0]['title'] }}</span>
                    </a>
                @endif
            </div>
        @endforeach
    </div>
</div>
