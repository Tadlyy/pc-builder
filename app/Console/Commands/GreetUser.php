<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class GreetUser extends Command
{
    // 1. So heisst dein Befehl später im Terminal (inklusive einer Variable "name")
    protected $signature = 'app:greet {name=Entwickler}';

    // 2. Kurze Beschreibung für die Befehlsübersicht
    protected $description = 'Gibt eine coole Begrüßung im Terminal aus';

    // 3. Hier passiert die eigentliche Action!
    public function handle()
    {
        // Den Namen aus dem Befehl auslesen
        $name = $this->argument('name');

        // Verschiedene Konsolen-Ausgaben testen
        $this->info("Hallo $name! System läuft stabil. 🟢");      // info = grüner Text
        $this->warn("Das ist eine Warnung in Gelb. 🟡");           // warn = gelber Text
        $this->error("Und das wäre eine Fehlermeldung! 🔴");       // error = roter (Hintergrund-)Text

        // Sagt Laravel, dass der Befehl erfolgreich war
        return Command::SUCCESS; 
    }
}
