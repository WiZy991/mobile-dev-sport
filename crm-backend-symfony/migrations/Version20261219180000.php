<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Migration\MigrationHelpers;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Уже существующие клиенты не должны потерять вход после включения
 * обязательного подтверждения email для новых регистраций.
 */
final class Version20261219180000 extends AbstractMigration
{
    use MigrationHelpers;

    public function getDescription(): string
    {
        return 'users.email_verified_at: подтвердить email у аккаунтов, созданных до обязательной проверки';
    }

    public function up(Schema $schema): void
    {
        if (!$this->tableExists('users') || !$this->columnExists('users', 'email_verified_at')) {
            return;
        }

        $this->connection->executeStatement(
            'UPDATE users SET email_verified_at = CURRENT_TIMESTAMP WHERE email_verified_at IS NULL'
        );
    }

    public function down(Schema $schema): void
    {
    }
}
