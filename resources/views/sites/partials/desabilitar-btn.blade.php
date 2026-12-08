<form method="POST" action="sites/{{ $site->id }}/disable">
  @csrf
  {{-- <span class="fa-stack">
    <i class="fas fa-camera fa-stack-1x"></i>
    <i class="fas fa-ban fa-stack-1x" style="color:Tomato"></i>
  </span> --}}
  <button type="submit" class="btn btn-info py-0 font-weight-bold">Desabilitar</button>
</form>
