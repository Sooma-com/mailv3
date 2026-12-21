<?php
declare(strict_types=1);

class reset_password_directory_db implements reset_password_directory_driver {
    public $rc;
    private $_db = null;
    public function __construct() {
        $this->rc = rcmail::get_instance();
    }
    private function db() {
        if ($this->_db === null) {
            $db_config = $this->rc->config->get('reset_password_sooma_db');
            $dsn = sprintf('pgsql:host=%s;port=%d;dbname=%s', 
                $db_config['host'], 
                $db_config['port'], 
                $db_config['dbname']
            );
            $db = new PDO($dsn, $db_config['username'], $db_config['password']);
            $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $this->_db = $db;
        }
        return $this->_db;
    }
    public function db_exec($query, $params) {
        $stmt = $this->db()->prepare($query);
        foreach ($params as $key => $value) $stmt->bindValue($key, $value);
        $stmt->execute();
        return $stmt->rowCount();
    }

    public function db_query_row($query, $params) {
        $stmt = $this->db()->prepare($query);
        foreach ($params as $key => $value) $stmt->bindValue($key, $value);
        $stmt->execute();
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        return $result;
    }
    public function retrieve_recovery_contacts(string $username, string $domain): array {
        $result = $this->db_query_row(<<<EOQ
SELECT
 email_credential.hash AS recovery_email,
 phone_credential.hash AS recovery_phone
FROM
 profissional_emails
 JOIN profissional_domains ON profissional_domains.id = profissional_emails.parent
 LEFT JOIN profissional_email_user_credential AS email_credential ON (email_credential.email_id, email_credential.type) = (profissional_emails.id, 'recovery_email')
 LEFT JOIN profissional_email_user_credential AS phone_credential ON (phone_credential.email_id, phone_credential.type) = (profissional_emails.id, 'recovery_phone')
WHERE
 (profissional_emails.username, profissional_domains.name, profissional_emails.type) = (LOWER(:user), LOWER(:domain), 'u')
EOQ,
            [
                ':user' => $username,
                ':domain' => $domain,
        ]);
        // Fall back to horde prefs only if no recovery credentials were ever stored. A stored
        // empty value means the contact was explicitly cleared in the settings page.
        if (!$result || ($result['recovery_email'] === null && $result['recovery_phone'] === null)) {
            $result = $this->db_query_row(<<<EOQ
SELECT
 recovery_email.value AS recovery_email,
 recovery_phone.value AS recovery_phone
FROM
 (
  SELECT horde_prefs.pref_uid, convert_from(pref_value, 'utf-8') AS value
  FROM horde_prefs
  WHERE
   pref_uid = LOWER(:user) || '@' || LOWER(:domain)
   AND pref_name = 'alternate_email'
  ) AS recovery_email
 FULL JOIN (
  SELECT
   horde_prefs.pref_uid,
   convert_from(pref_value, 'utf-8') AS value
   from horde_prefs
   where
    pref_uid = LOWER(:user) || '@' || LOWER(:domain)
    AND pref_name = 'recovery_phone'
 ) AS recovery_phone on recovery_email.pref_uid = recovery_phone.pref_uid
EOQ,
            [
                ':user' => $username,
                ':domain' => $domain,
            ]);
        }
        if (!$result) return [null, null, true];
        $result = array_map(function ($value) { return ($value === null || $value === '') ? null : $value; }, array_values($result));
        $result[] = true;
        return $result;
    }
    public function save_recovery_contacts(string $username, string $domain, ?string $recovery_email, ?string $recovery_phone): void {
        $account = $this->db_query_row(<<<EOQ
SELECT profissional_emails.id
FROM
 profissional_emails
 JOIN profissional_domains ON profissional_domains.id = profissional_emails.parent
WHERE
 (profissional_emails.username, profissional_domains.name, profissional_emails.type) = (LOWER(:user), LOWER(:domain), 'u')
EOQ,
            [
                ':user' => $username,
                ':domain' => $domain,
            ]);
        if (!$account) throw new \Exception(sprintf('Account %s@%s not found', $username, $domain));
        $this->db()->beginTransaction();
        try {
            foreach ([
                'recovery_email' => [$recovery_email, 'Recovery email'],
                'recovery_phone' => [$recovery_phone, 'Recovery phone'],
            ] as $type => list($value, $name)) {
                // Cleared contacts are stored as an empty value, so that the horde prefs fallback is not used
                $params = [
                    ':email_id' => $account['id'],
                    ':type' => $type,
                    ':hash' => $value ?? '',
                ];
                $updated = $this->db_exec('UPDATE profissional_email_user_credential SET hash = :hash, last_update = NOW() WHERE (email_id, type) = (:email_id, :type)', $params);
                if ($updated === 0) {
                    $this->db_exec('INSERT INTO profissional_email_user_credential (email_id, type, hash, name) VALUES (:email_id, :type, :hash, :name)', $params + [':name' => $name]);
                }
            }
            $this->db()->commit();
        } catch (\Throwable $e) {
            $this->db()->rollBack();
            throw $e;
        }
    }
}