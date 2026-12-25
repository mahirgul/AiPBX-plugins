<?php

declare(strict_types=1);

/**
 * The connectors write their results and errors in English (scripts and tests read them);
 * the pages show them in the user's language with this table. A message without a
 * translation is shown as it is.
 */
return static function (string $lang): Closure {
    $tables = [
        'it' => [
            '/^GLPI accepted the tokens\.$/' => 'GLPI ha accettato i token.',
            '/^Zammad accepted the token \(user (.*)\)\.$/' => 'Zammad ha accettato il token (utente $1).',
            '/^osTicket accepted the API key\.$/' => 'osTicket ha accettato la chiave API.',
            '/^Redmine accepted the key \(user (.*)\)\.$/' => 'Redmine ha accettato la chiave (utente $1).',
            '/^The templates are valid\. Set a test address to check the connection too\.$/' => 'I modelli sono validi. Imposta un indirizzo di prova per controllare anche la connessione.',
            '/^The helpdesk answered HTTP (\d+)\.$/' => 'L\'helpdesk ha risposto HTTP $1.',
            '/^Messages go to (.*) with the PBX e-mail settings\.$/' => 'I messaggi vanno a $1 con le impostazioni email del centralino.',
            '/^(.*) refused the credentials \(HTTP (\d+)\)\.$/' => '$1 ha rifiutato le credenziali (HTTP $2).',
            '/^(.*) answered HTTP (\d+)(.*)$/' => '$1 ha risposto HTTP $2$3',
            '/^(.*) did not answer with JSON\.$/' => '$1 non ha risposto in JSON.',
            '/^(.*): setting "(.*)" is empty\.$/' => '$1: l\'impostazione "$2" è vuota.',
            '/^(.*): no answer$/' => '$1: nessuna risposta',
            '/^(.*): The helpdesk host could not be resolved\.$/' => '$1: il nome del server helpdesk non si risolve.',
            '/^(.*): The helpdesk server refused the connection\.$/' => '$1: il server helpdesk ha rifiutato la connessione.',
            '/^(.*): The helpdesk server did not answer in time\.$/' => '$1: il server helpdesk non ha risposto in tempo.',
            '/^(.*): TLS error: check the helpdesk certificate\.$/' => '$1: errore TLS, controlla il certificato dell\'helpdesk.',
            '/^(.*): The helpdesk answer is too large\.$/' => '$1: la risposta dell\'helpdesk è troppo grande.',
            '/^(.*): Blocked helpdesk server address\.$/' => '$1: indirizzo del server helpdesk non consentito.',
            '/^(.*): Connection to the helpdesk failed \(cURL (\d+)\)\.$/' => '$1: connessione all\'helpdesk non riuscita (cURL $2).',
            '/^Unexpected answer from osTicket \(HTTP (\d+)\)\.$/' => 'Risposta inattesa da osTicket (HTTP $1).',
            '/^osTicket refused the API key \(it must be created for the PBX\'s IP address\)\.$/' => 'osTicket ha rifiutato la chiave API (va creata per l\'indirizzo IP del centralino).',
            '/^osTicket needs the requester\'s e-mail: add it to the PBX user\.$/' => 'osTicket richiede l\'email del richiedente: aggiungila all\'utente del centralino.',
            '/^(.*) did not return (?:the ticket number|the ticket|the issue|a session)(.*)$/' => '$1 non ha restituito il ticket$2',
            '/^Helpdesk: no ticket id at "(.*)" in the answer\.$/' => 'Helpdesk: nessun ID ticket in "$1" nella risposta.',
            '/^Custom HTTP: the body template is not valid JSON once filled in\.$/' => 'HTTP personalizzato: il modello del corpo, compilato, non è JSON valido.',
            '/^Custom HTTP: header lines must look like "Name: value"\.$/' => 'HTTP personalizzato: le intestazioni vanno scritte come "Nome: valore".',
            '/^Custom HTTP: header (.*) is set by the PBX\.$/' => 'HTTP personalizzato: l\'intestazione $1 la imposta il centralino.',
            '/^Unknown placeholder \{(.*)\}\.$/' => 'Segnaposto sconosciuto {$1}.',
            '/^E-mail: the helpdesk mailbox address is not valid\.$/' => 'Email: l\'indirizzo della casella dell\'helpdesk non è valido.',
            '/^E-mail: the PBX could not send the message \(check the e-mail settings\)\.$/' => 'Email: il centralino non è riuscito a inviare il messaggio (controlla le impostazioni email).',
            '/^Redmine: set the project identifier\.$/' => 'Redmine: imposta l\'identificativo del progetto.',
            '/^Choose a helpdesk in the settings\.$/' => 'Scegli un helpdesk nelle impostazioni.',
            '/^Opening tickets is switched off\.$/' => 'L\'apertura dei ticket è disattivata.',
            '/^Write a title or a description\.$/' => 'Scrivi un titolo o una descrizione.',
            '/^The description is too long\.$/' => 'La descrizione è troppo lunga.',
            '/^Ticket not found\.$/' => 'Ticket non trovato.',
            '/^The helpdesk address is empty\.$/' => 'L\'indirizzo dell\'helpdesk è vuoto.',
            '/^The helpdesk address is not valid\.$/' => 'L\'indirizzo dell\'helpdesk non è valido.',
            '/^The helpdesk address must start with https:\/\/ or http:\/\/\.$/' => 'L\'indirizzo dell\'helpdesk deve iniziare con https:// o http://.',
            '/^The helpdesk address must start with https:\/\/ \(plain HTTP only with "Allow plain HTTP"\)\.$/' => 'L\'indirizzo dell\'helpdesk deve iniziare con https:// (HTTP in chiaro solo con "Consenti HTTP in chiaro").',
            '/^The helpdesk address must not contain credentials, \? or #\.$/' => 'L\'indirizzo dell\'helpdesk non deve contenere credenziali, ? o #.',
            '/^The request address is not valid\.$/' => 'L\'indirizzo della richiesta non è valido.',
            '/^The request address must start with (.*)\.$/' => 'L\'indirizzo della richiesta deve iniziare con $1.',
            '/^The request address must not contain credentials or #\.$/' => 'L\'indirizzo della richiesta non deve contenere credenziali o #.',
        ],
    ];
    $table = $tables[strtolower(substr($lang, 0, 2))] ?? [];
    return static function (string $message) use ($table): string {
        foreach ($table as $pattern => $replacement) {
            if (preg_match($pattern, $message)) {
                return (string) preg_replace($pattern, $replacement, $message, 1);
            }
        }
        return $message;
    };
};
