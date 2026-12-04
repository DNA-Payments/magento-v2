<?php

namespace Dna\Payment\Setup\Patch\Data;

use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;

/**
 * Client secrets used to be saved as plain text. They are now saved through the Encrypted
 * backend model, so encrypt the values already stored in core_config_data (all scopes).
 */
class EncryptClientSecrets implements DataPatchInterface
{
    private const PATHS = [
        'payment/dna_payment/client_secret',
        'payment/dna_payment/client_secret_test',
    ];

    private $moduleDataSetup;
    private $encryptor;

    public function __construct(ModuleDataSetupInterface $moduleDataSetup, EncryptorInterface $encryptor)
    {
        $this->moduleDataSetup = $moduleDataSetup;
        $this->encryptor = $encryptor;
    }

    public function apply()
    {
        $connection = $this->moduleDataSetup->getConnection();
        $table = $this->moduleDataSetup->getTable('core_config_data');

        $rows = $connection->fetchAll(
            $connection->select()
                ->from($table, ['config_id', 'value'])
                ->where('path IN (?)', self::PATHS)
        );

        foreach ($rows as $row) {
            $value = (string)$row['value'];
            // Skip empty values and values that are already encrypted.
            if ($value === '' || preg_match('/^\d+:\d+:/', $value)) {
                continue;
            }
            $connection->update(
                $table,
                ['value' => $this->encryptor->encrypt($value)],
                ['config_id = ?' => (int)$row['config_id']]
            );
        }

        return $this;
    }

    public static function getDependencies()
    {
        return [];
    }

    public function getAliases()
    {
        return [];
    }
}
