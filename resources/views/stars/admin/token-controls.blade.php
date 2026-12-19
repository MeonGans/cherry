<div class="flex flex-wrap gap-3">
    <form action="{{ route('stars.token') }}" method="post">@csrf<button class="btn btn-outline-primary">Видати новий токен</button></form>
    <form action="{{ route('stars.token') }}" method="post">@csrf @method('DELETE')<button class="btn btn-outline-danger">Відкликати токен</button></form>
</div>
