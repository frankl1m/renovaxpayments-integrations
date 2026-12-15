<?php
// Minimal stand-ins for the WHMCS functions that the module uses (WHMCS itself is proprietary). SQLite file in RNX_DB.

namespace WHMCS\Database {

    class Capsule
    {
        private $table;
        private $joins = '';
        private $where = [];
        private $args = [];

        public static function pdo()
        {
            static $pdo;
            return $pdo = $pdo ?: new \PDO('sqlite:' . getenv('RNX_DB'), null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        }
        public static function connection() { return new self; }
        public function selectOne() { return (object) ['ok' => getenv('RNX_NO_LOCK') ? 0 : 1]; }
        public static function table($name) { $q = new self; $q->table = $name; return $q; }
        public function join($table, $a, $op, $b) { $this->joins .= " JOIN $table ON $a $op $b"; return $this; }
        public function where($column, $op, $value = null)
        {
            if (func_num_args() === 2) { [$op, $value] = ['=', $op]; }
            $this->where[] = "$column $op ?";
            $this->args[] = $value;
            return $this;
        }
        private function run($sql, array $before = [])
        {
            $q = self::pdo()->prepare($sql . ' WHERE ' . implode(' AND ', $this->where));
            $q->execute(array_merge($before, $this->args));
            return $q;
        }
        public function first(array $columns)
        {
            return $this->run('SELECT ' . implode(',', $columns) . " FROM $this->table$this->joins")->fetch(\PDO::FETCH_OBJ) ?: null;
        }
        public function value($column) { $row = $this->first([$column]); return $row ? $row->$column : null; }
        public function update(array $set)
        {
            return $this->run("UPDATE $this->table SET " . implode(',', array_map(function ($c) { return "$c = ?"; }, array_keys($set))), array_values($set));
        }
    }
}

namespace {

    use WHMCS\Database\Capsule;

    define('WHMCS', true);

    function getGatewayVariables($name)
    {
        return ['type' => 'Invoices', 'webhook_secret' => 's3cret', 'systemurl' => 'https://billing.example/whmcs/',
            'convertto' => getenv('RNX_CONVERT') ?: ''];
    }
    function logTransaction($gateway, $data, $result)
    {
        Capsule::pdo()->prepare('INSERT INTO log VALUES (?)')->execute([$result . ' ' . json_encode($data)]);
    }
    function checkCbInvoiceID($id)
    {
        Capsule::table('tblinvoices')->where('id', $id)->first(['id']) ?: die('Invoice ID Not Found');
        return $id;
    }
    function checkCbTransID($id)
    {
        if (Capsule::table('tblaccounts')->where('transid', $id)->first(['transid'])) { die; }
    }
    function convertCurrency($amount, $from, $to) { return $amount * 59.9; }
    function addInvoicePayment($invoice, $transid, $amount, $fee, $gateway)
    {
        if (getenv('RNX_FAIL')) { throw new \Exception('database is gone'); }
        Capsule::pdo()->prepare('INSERT INTO tblaccounts VALUES (?,?,?,?,?,?)')
            ->execute([$invoice, $transid, $amount, $fee, $gateway, 'Invoice Payment']);
        return true;
    }
}
