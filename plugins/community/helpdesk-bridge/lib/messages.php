<?php

declare(strict_types=1);

/**
 * The connectors write their results and errors in English (scripts and tests read them);
 * the pages show them in the user's language: each English message is matched here and
 * replaced by lang/<code>.json "msg.<id>", where $1, $2… are the parts in brackets.
 * A message without a match is shown as it is.
 */
return static function (string $lang): Closure {
    $patterns = [
        'glpi_ok' => '/^GLPI accepted the tokens\.$/',
        'glpi_ok_no_users' => '/^GLPI accepted the tokens, but its user cannot read users: requesters are added by e-mail only\.$/',
        'zammad_agent' => '/^Zammad: the token needs the ticket\.agent permission \(user (.*)\)\.$/',
        'zammad_group' => '/^Zammad: there is no group "(.*)"\.$/',
        'redmine_not_admin' => '/^Redmine: "Act as requester" needs an administrator\'s API key \(user (.*) is not one\)\.$/',
        'redmine_no_project' => '/^Redmine: project "(.*)" not found, or user (.*) cannot see it\.$/',
        'zammad_ok' => '/^Zammad accepted the token \(user (.*)\)\.$/',
        'osticket_ok' => '/^osTicket accepted the API key\.$/',
        'redmine_ok' => '/^Redmine accepted the key \(user (.*)\)\.$/',
        'custom_templates_ok' => '/^The templates are valid\. Set a test address to check the connection too\.$/',
        'http_answer' => '/^The helpdesk answered HTTP (\d+)\.$/',
        'email_ok' => '/^Messages go to (.*) with the PBX e-mail settings\.$/',
        'refused_credentials' => '/^(.*) refused the credentials \(HTTP (\d+)\)\.$/',
        'refused_permission' => '/^(.*) refused the request: the account lacks a permission \(HTTP (\d+)\)\.$/',
        'answered_http' => '/^(.*) answered HTTP (\d+)(.*)$/',
        'not_json' => '/^(.*) did not answer with JSON\.$/',
        'setting_empty' => '/^(.*): setting "(.*)" is empty\.$/',
        'no_answer' => '/^(.*): no answer$/',
        'dns' => '/^(.*): The helpdesk host could not be resolved\.$/',
        'refused_connection' => '/^(.*): The helpdesk server refused the connection\.$/',
        'timeout' => '/^(.*): The helpdesk server did not answer in time\.$/',
        'tls' => '/^(.*): TLS error: check the helpdesk certificate\.$/',
        'too_large' => '/^(.*): The helpdesk answer is too large\.$/',
        'blocked' => '/^(.*): Blocked helpdesk server address\.$/',
        'curl' => '/^(.*): Connection to the helpdesk failed \(cURL (\d+)\)\.$/',
        'osticket_unexpected' => '/^Unexpected answer from osTicket \(HTTP (\d+)\)\.$/',
        'osticket_key' => '/^osTicket refused the API key \(it must be created for the PBX\'s IP address\)\.$/',
        'needs_email' => '/^(osTicket|Zammad) needs the requester\'s e-mail: add it to the PBX user\.$/',
        'no_ticket' => '/^(.*) did not return (?:the ticket number|the ticket|the issue|a session)(.*)$/',
        'no_ticket_id' => '/^Helpdesk: no ticket id at "(.*)" in the answer\.$/',
        'custom_body_json' => '/^Custom HTTP: the body template is not valid JSON once filled in\.$/',
        'custom_header_format' => '/^Custom HTTP: header lines must look like "Name: value"\.$/',
        'custom_header_reserved' => '/^Custom HTTP: header (.*) is set by the PBX\.$/',
        'unknown_placeholder' => '/^Unknown placeholder \{(.*)\}\.$/',
        'email_invalid' => '/^E-mail: the helpdesk mailbox address is not valid\.$/',
        'email_send' => '/^E-mail: the PBX could not send the message \(check the e-mail settings\)\.$/',
        'redmine_project' => '/^Redmine: set the project identifier\.$/',
        'choose_helpdesk' => '/^Choose a helpdesk in the settings\.$/',
        'switched_off' => '/^Opening tickets is switched off\.$/',
        'write_title' => '/^Write a title or a description\.$/',
        'too_long' => '/^The description is too long\.$/',
        'not_found' => '/^Ticket not found\.$/',
        'colleague_unconfirmed' => '/^The colleague could not be confirmed: open the ticket for yourself, or start again from the message or the call\.$/',
        'address_empty' => '/^The helpdesk address is empty\.$/',
        'address_invalid' => '/^The helpdesk address is not valid\.$/',
        'address_scheme_http' => '/^The helpdesk address must start with https:\/\/ or http:\/\/\.$/',
        'address_scheme_https' => '/^The helpdesk address must start with https:\/\/ \(plain HTTP only with "Plain HTTP" ticked\)\.$/',
        'address_parts' => '/^The helpdesk address must not contain credentials, \? or #\.$/',
        'request_invalid' => '/^The request address is not valid\.$/',
        'request_scheme' => '/^The request address must start with (.*)\.$/',
        'request_parts' => '/^The request address must not contain credentials or #\.$/',
        'read_only' => '/^Read-only accounts cannot open tickets\.$/',
    ];
    $strings = (require __DIR__ . '/lang.php')($lang);
    return static function (string $message) use ($patterns, $strings): string {
        foreach ($patterns as $id => $pattern) {
            if (preg_match($pattern, $message)) {
                $text = $strings['msg.' . $id] ?? '';
                return $text === '' ? $message : (string) preg_replace($pattern, str_replace('\\', '\\\\', $text), $message, 1);
            }
        }
        return $message;
    };
};
