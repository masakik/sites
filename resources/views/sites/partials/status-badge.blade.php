@if ($asButton ?? false)
  <span class="btn {{ str_replace('badge-', 'btn-', $site->status_badge['class']) }} py-0 font-weight-bold">
    {{ $site->status_badge['label'] }}
  </span>
@else
  <span class="badge {{ $site->status_badge['class'] }}">
    {{ $site->status_badge['label'] }}
  </span>
@endif
