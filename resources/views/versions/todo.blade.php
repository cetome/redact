{{-- "Elements to complete": everything still missing on the version (App\Assessment\Remaining),
     one group per step, each line leading to the place to complete it (owner 2026-12-08). --}}
<x-layouts.app :title="__('todo.title')">
    <x-slot:subnav><x-version-nav :version="$version" active="todo" /></x-slot:subnav>
    @php
        $groups = $remaining->groups();
        $total = $remaining->count();
    @endphp
    <x-read-only-notice :access="$access" :version="$version" />

    <x-ui.page-header :title="__('todo.title')" :muted="$total > 0 ? (string) $total : null" :subtitle="__('todo.intro')">
        <x-slot:eyebrow><x-ui.version-label :version="$version" /></x-slot:eyebrow>
    </x-ui.page-header>

    {{-- Something REDact filled in is not saved yet: one button saves it all. --}}
    @if ($unsaved > 0)
        <form method="POST" action="{{ route('versions.save-all', $version) }}" class="a-einfo-prefill-bar a-einfo-prefill-all mb-4!">
            @csrf
            <x-lucide-boxes aria-hidden="true" />
            <p>
                <span>{{ trans_choice('einfo.prefill.pending', $unsaved, ['count' => $unsaved]) }}</span>
                <span class="a-einfo-prefill-check">{{ __('einfo.prefill.check_all') }}</span>
            </p>
            <button type="submit" class="a-btn a-btn-primary a-btn-sm"><x-lucide-save-all aria-hidden="true" />{{ __('einfo.prefill.accept_all') }}</button>
        </form>
    @endif

    @if ($groups === [])
        <x-ui.empty icon="circle-check" :title="__('todo.nothing')" :text="__('todo.nothing_help')" />
    @else
        <div class="a-toolbar" data-filter-scope>
            <x-ui.search target="#todo-groups" :placeholder="__('todo.filter_placeholder')" :label="__('todo.filter')" />
            <span class="a-toolbar-count" data-filter-count data-template="{{ __('ui.shown') }}"></span>
            {{-- One chip per step that has something left: jumps to its group. --}}
            <nav class="a-todo-jump" aria-label="{{ __('ui.steps') }}">
                @foreach ($groups as $group)
                    <a href="#{{ $group['anchor'] }}" @class(['a-todo-chip', 'is-later' => $group['later']])>
                        <x-dynamic-component :component="'lucide-'.$group['icon']" aria-hidden="true" />
                        <span>{{ $group['label'] }}</span>
                        <b>{{ $group['count'] }}</b>
                    </a>
                @endforeach
            </nav>
        </div>

        <div id="todo-groups" class="a-todo">
            <p class="a-help" data-filter-empty hidden>{{ __('todo.filter_none') }}</p>
            @foreach ($groups as $group)
                <section class="a-table-wrap a-todo-group" id="{{ $group['anchor'] }}" data-filter-group aria-labelledby="{{ $group['anchor'] }}-title">
                    <div class="a-todo-head">
                        <h2 class="a-h3" id="{{ $group['anchor'] }}-title">
                            <x-dynamic-component :component="'lucide-'.$group['icon']" aria-hidden="true" />
                            {{ $group['label'] }}
                            <span class="a-badge a-badge-neutral">{{ $group['count'] }}</span>
                            @if ($group['later'])<span class="a-badge a-badge-outline">{{ __('todo.later') }}</span>@endif
                        </h2>
                        <a href="{{ $group['href'] }}" class="a-btn a-btn-ghost a-btn-sm">{{ __('todo.open_step') }}<x-lucide-arrow-right aria-hidden="true" /></a>
                    </div>
                    <table class="a-table a-todo-table">
                        <colgroup><col class="a-todo-col-what"><col><col class="a-todo-col-state"></colgroup>
                        <thead class="a-sr-only">
                            <tr>
                                <th scope="col">{{ __('todo.columns.what') }}</th>
                                <th scope="col">{{ __('todo.columns.missing') }}</th>
                                <th scope="col">{{ __('todo.columns.state') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($group['rows'] as $row)
                                <tr data-filter-item data-search="{{ $row['label'] }} {{ $row['detail'] }} {{ $group['label'] }}">
                                    <th scope="row"><a class="a-row-link" data-row-link href="{{ $row['href'] }}">{{ $row['label'] }}</a></th>
                                    <td class="a-todo-detail">{{ $row['detail'] }}</td>
                                    <td class="a-todo-state">@if ($row['status'])<x-eval-status :status="$row['status']" />@endif @if ($row['count'] > 1)<span class="a-todo-n">{{ $row['count'] }}</span>@endif<x-lucide-chevron-right class="a-todo-go" aria-hidden="true" /></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </section>
            @endforeach
        </div>
    @endif
</x-layouts.app>
