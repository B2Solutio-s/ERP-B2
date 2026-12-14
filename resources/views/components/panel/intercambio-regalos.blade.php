<?php

use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Component;

new #[Layout('layouts.panel', ['title' => 'Intercambio de regalos'])] class extends Component
{
    public function mount(): void
    {
        abort_unless(Auth::user()?->esAdmin(), 403);
    }
};
?>

<div>
    <div id="intercambio-regalos" data-modo="admin" data-datos-url="{{ route('intercambio.admin.datos') }}" data-correos-url="{{ route('intercambio.admin.correos') }}" data-registro-url="{{ route('intercambio.admin.registro') }}" wire:ignore></div>
    @vite('resources/js/intercambio-regalos.jsx')
</div>
