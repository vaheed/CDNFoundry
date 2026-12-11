{{-- Administrator panel: opens the icon group that holds the current page and folds the others, on load and after every navigation. --}}
<div
    class="cdn-sidebar-footer"
    data-testid="sidebar-footer"
    x-data="{
        foldToCurrentGroup() {
            document.querySelectorAll('.fi-sidebar-group[data-group-label]').forEach((group) => {
                if (! group.querySelector(':scope > .fi-sidebar-group-btn > .fi-icon')) return
                const label = group.dataset.groupLabel
                if ($store.sidebar.groupIsCollapsed(label) === group.classList.contains('fi-active')) $store.sidebar.toggleCollapsedGroup(label)
            })
        },
    }"
    x-init="$nextTick(() => foldToCurrentGroup())"
    x-on:livewire:navigated.window="$nextTick(() => foldToCurrentGroup())"
>
    <a href="https://cdnfoundry.github.io/CDNFoundry/" target="_blank" rel="noopener" class="cdn-sidebar-link" data-testid="sidebar-docs-link">
        <x-filament::icon icon="phosphor-book-open" class="size-4" aria-hidden="true" />
        Documentation
    </a>
    <span class="cdn-mono" data-testid="sidebar-version">v{{ config('release.version') }}</span>
</div>
