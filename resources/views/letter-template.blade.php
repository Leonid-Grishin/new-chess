<h1>Новая заявка с сайта a5chess.ru</h1>
<p>Имя: {{ $requestData->name }}</p>
@if($requestData->phone)
    <p>Телефон: {{ $requestData->phone }}</p>
@endif
<p>Позиция: {{ $requestData->place }}</p>
