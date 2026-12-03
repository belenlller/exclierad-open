@extends('errors.layout')

@section('code', $exception->getStatusCode())
@section('title', 'Algo salió mal')
@section('message', 'Ocurrió un error de nuestro lado. Intente de nuevo en unos minutos; si continúa, comuníquese con la clínica.')
