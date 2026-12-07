{{-- Преподаватель в графике: клик — «Перевести в…», Ctrl/⌘ + клик — выбрать, можно перетащить на другой график. --}}
<span class="ws-chip" style="--c: {{ $c }}" draggable="true" wire:key="t-{{ $t['id'] }}"
    title="{{ $t['name'] }}{{ $t['dept'] ? ' · '.$t['dept'] : '' }} — нажмите, чтобы перевести; Ctrl/⌘ + клик — выбрать нескольких"
    :class="{
        'is-sel': selected.includes({{ $t['id'] }}),
        'is-match': isMatch(@js($t['search'])),
        'is-dim': q.trim() !== '' && !isMatch(@js($t['search'])),
        'is-drag': dragIds.includes({{ $t['id'] }}),
    }"
    @click="chipClick($event, {{ $t['id'] }})"
    @dragstart="dragStart($event, {{ $t['id'] }})"
    @dragend="dragEnd()">
    <span class="dot"></span>
    <span>{{ $t['name'] }}</span>
    @if ($t['dept'])
        <span class="dept">{{ $t['dept'] }}</span>
    @endif
</span>
