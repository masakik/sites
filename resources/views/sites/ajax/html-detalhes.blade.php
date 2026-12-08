@if (!empty($html->info['error']) || !empty($html->info['errorMsg']))
  <div class="alert alert-warning mb-1">
    <i class="fas fa-exclamation-triangle text-warning"></i>
    {{ trim(($html->info['error'] ?? '') . ' ' . ($html->info['errorMsg'] ?? '')) }}
  </div>
@else
  <div>
    Uso em disco: <b>{{ $html->gerenciador['disk-usage'] ?? '-' }}</b>
    @if (!empty($html->info['date']))
      <small class="text-muted ml-2">({{ $html->info['date'] }})</small>
    @endif
  </div>
@endif

{{-- aqui carrega os dados que serão exibidos no div do card do gerenciador --}}
<div class="d-none gerenciador-data">
  @foreach ($html->gerenciador as $k => $v)
    {{ $k }}: <b>{{ $v }}</b><br>
  @endforeach
</div>
