@extends('errors.layout')

@section('code', $exception->getStatusCode())
@section('title', 'No pudimos atender la solicitud')
@section('message', 'Revise la dirección o vuelva a intentarlo desde el inicio.')
