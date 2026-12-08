<form method="POST" action="sites/{{ $site->id }}/enable">
  @csrf
  <button type="submit" class="btn btn-success py-0 font-weight-bold">Habilitar</button>
</form>
