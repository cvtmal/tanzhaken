<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The five tables of the Payments module: where a teacher is paid, course prices, asked-for passes,
 * statement imports (counts only) and the bank payments that credited a pass or wait for the teacher.
 * The DDL of each branch is Doctrine's own dump of the mapping (SQLite and MariaDB 11.4).
 */
final class Version20261231115819 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create the pass renewal and bank payment tables';
    }

    public function up(Schema $schema): void
    {
        $platform = $this->connection->getDatabasePlatform();

        if ($platform instanceof SQLitePlatform) {
            $this->addSql('CREATE TABLE payment_profile (id BLOB NOT NULL, enabled BOOLEAN NOT NULL, holder VARCHAR(70) NOT NULL, street VARCHAR(70) NOT NULL, house_number VARCHAR(16) NOT NULL, postal_code VARCHAR(16) NOT NULL, town VARCHAR(35) NOT NULL, country VARCHAR(2) NOT NULL, iban VARCHAR(34) NOT NULL, currency VARCHAR(3) NOT NULL, lessons INTEGER NOT NULL, amount INTEGER NOT NULL, updated_at DATETIME NOT NULL, teacher_id BLOB NOT NULL, PRIMARY KEY (id), CONSTRAINT FK_981EA4E541807E1D FOREIGN KEY (teacher_id) REFERENCES teacher (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
            $this->addSql('CREATE UNIQUE INDEX uk_payment_profile_teacher ON payment_profile (teacher_id)');
            $this->addSql('CREATE TABLE course_pass_price (id BLOB NOT NULL, lessons INTEGER NOT NULL, amount INTEGER NOT NULL, course_id BLOB NOT NULL, PRIMARY KEY (id), CONSTRAINT FK_8F5405A9591CC992 FOREIGN KEY (course_id) REFERENCES course (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
            $this->addSql('CREATE UNIQUE INDEX uk_course_pass_price_course ON course_pass_price (course_id)');
            $this->addSql('CREATE TABLE statement_import (id BLOB NOT NULL, format VARCHAR(60) NOT NULL, imported_at DATETIME NOT NULL, credited INTEGER NOT NULL, to_review INTEGER NOT NULL, already_imported INTEGER NOT NULL, other_income INTEGER NOT NULL, unreadable INTEGER NOT NULL, teacher_id BLOB NOT NULL, PRIMARY KEY (id), CONSTRAINT FK_A47FB79341807E1D FOREIGN KEY (teacher_id) REFERENCES teacher (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
            $this->addSql('CREATE INDEX idx_statement_import_teacher ON statement_import (teacher_id, imported_at)');
            $this->addSql('CREATE INDEX IDX_A47FB79341807E1D ON statement_import (teacher_id)');
            $this->addSql('CREATE TABLE bank_payment (id BLOB NOT NULL, booked_on DATE NOT NULL, amount INTEGER NOT NULL, currency VARCHAR(3) NOT NULL, payer_name VARCHAR(140) DEFAULT NULL, payer_iban VARCHAR(34) DEFAULT NULL, text VARCHAR(500) NOT NULL, bank_reference VARCHAR(64) DEFAULT NULL, fingerprint CHAR(64) NOT NULL, occurrence INTEGER NOT NULL, status VARCHAR(16) NOT NULL, basis VARCHAR(16) DEFAULT NULL, reason VARCHAR(32) DEFAULT NULL, resolved_at DATETIME DEFAULT NULL, teacher_id BLOB NOT NULL, import_id BLOB NOT NULL, suggested_enrollment_id BLOB DEFAULT NULL, PRIMARY KEY (id), CONSTRAINT FK_43BCECA341807E1D FOREIGN KEY (teacher_id) REFERENCES teacher (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_43BCECA3B6A263D9 FOREIGN KEY (import_id) REFERENCES statement_import (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_43BCECA37DA17654 FOREIGN KEY (suggested_enrollment_id) REFERENCES enrollment (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)');
            $this->addSql('CREATE INDEX idx_bank_payment_teacher_status ON bank_payment (teacher_id, status)');
            $this->addSql('CREATE INDEX idx_bank_payment_suggestion ON bank_payment (suggested_enrollment_id)');
            $this->addSql('CREATE INDEX idx_bank_payment_import ON bank_payment (import_id)');
            $this->addSql('CREATE UNIQUE INDEX uk_bank_payment_line ON bank_payment (teacher_id, fingerprint, occurrence)');
            $this->addSql('CREATE INDEX IDX_43BCECA341807E1D ON bank_payment (teacher_id)');
            $this->addSql('CREATE TABLE pass_request (id BLOB NOT NULL, reference_number CHAR(12) NOT NULL, lessons INTEGER NOT NULL, amount INTEGER NOT NULL, currency VARCHAR(3) NOT NULL, status VARCHAR(16) NOT NULL, open_marker BLOB DEFAULT NULL, created_at DATETIME NOT NULL, closed_at DATETIME DEFAULT NULL, enrollment_id BLOB NOT NULL, payment_id BLOB DEFAULT NULL, credit_grant_id BLOB DEFAULT NULL, PRIMARY KEY (id), CONSTRAINT FK_30687E638F7DB25B FOREIGN KEY (enrollment_id) REFERENCES enrollment (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_30687E634C3A3BB FOREIGN KEY (payment_id) REFERENCES bank_payment (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_30687E63F7E730CD FOREIGN KEY (credit_grant_id) REFERENCES credit_grant (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)');
            $this->addSql('CREATE INDEX idx_pass_request_enrollment ON pass_request (enrollment_id)');
            $this->addSql('CREATE INDEX idx_pass_request_payment ON pass_request (payment_id)');
            $this->addSql('CREATE UNIQUE INDEX uk_pass_request_reference ON pass_request (reference_number)');
            $this->addSql('CREATE UNIQUE INDEX uk_pass_request_open ON pass_request (open_marker)');
            $this->addSql('CREATE UNIQUE INDEX uk_pass_request_grant ON pass_request (credit_grant_id)');

            return;
        }

        if ($platform instanceof AbstractMySQLPlatform) {
            $this->addSql('CREATE TABLE payment_profile (id BINARY(16) NOT NULL, enabled TINYINT NOT NULL, holder VARCHAR(70) NOT NULL, street VARCHAR(70) NOT NULL, house_number VARCHAR(16) NOT NULL, postal_code VARCHAR(16) NOT NULL, town VARCHAR(35) NOT NULL, country VARCHAR(2) NOT NULL, iban VARCHAR(34) NOT NULL, currency VARCHAR(3) NOT NULL, lessons INT NOT NULL, amount INT NOT NULL, updated_at DATETIME NOT NULL, teacher_id BINARY(16) NOT NULL, UNIQUE INDEX uk_payment_profile_teacher (teacher_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
            $this->addSql('CREATE TABLE course_pass_price (id BINARY(16) NOT NULL, lessons INT NOT NULL, amount INT NOT NULL, course_id BINARY(16) NOT NULL, UNIQUE INDEX uk_course_pass_price_course (course_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
            $this->addSql('CREATE TABLE statement_import (id BINARY(16) NOT NULL, format VARCHAR(60) NOT NULL, imported_at DATETIME NOT NULL, credited INT NOT NULL, to_review INT NOT NULL, already_imported INT NOT NULL, other_income INT NOT NULL, unreadable INT NOT NULL, teacher_id BINARY(16) NOT NULL, INDEX idx_statement_import_teacher (teacher_id, imported_at), INDEX IDX_A47FB79341807E1D (teacher_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
            $this->addSql('CREATE TABLE bank_payment (id BINARY(16) NOT NULL, booked_on DATE NOT NULL, amount INT NOT NULL, currency VARCHAR(3) NOT NULL, payer_name VARCHAR(140) DEFAULT NULL, payer_iban VARCHAR(34) DEFAULT NULL, text VARCHAR(500) NOT NULL, bank_reference VARCHAR(64) DEFAULT NULL, fingerprint CHAR(64) NOT NULL, occurrence INT NOT NULL, status VARCHAR(16) NOT NULL, basis VARCHAR(16) DEFAULT NULL, reason VARCHAR(32) DEFAULT NULL, resolved_at DATETIME DEFAULT NULL, teacher_id BINARY(16) NOT NULL, import_id BINARY(16) NOT NULL, suggested_enrollment_id BINARY(16) DEFAULT NULL, INDEX idx_bank_payment_teacher_status (teacher_id, status), INDEX idx_bank_payment_suggestion (suggested_enrollment_id), INDEX idx_bank_payment_import (import_id), UNIQUE INDEX uk_bank_payment_line (teacher_id, fingerprint, occurrence), INDEX IDX_43BCECA341807E1D (teacher_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
            $this->addSql('CREATE TABLE pass_request (id BINARY(16) NOT NULL, reference_number CHAR(12) NOT NULL, lessons INT NOT NULL, amount INT NOT NULL, currency VARCHAR(3) NOT NULL, status VARCHAR(16) NOT NULL, open_marker BINARY(16) DEFAULT NULL, created_at DATETIME NOT NULL, closed_at DATETIME DEFAULT NULL, enrollment_id BINARY(16) NOT NULL, payment_id BINARY(16) DEFAULT NULL, credit_grant_id BINARY(16) DEFAULT NULL, INDEX idx_pass_request_enrollment (enrollment_id), INDEX idx_pass_request_payment (payment_id), UNIQUE INDEX uk_pass_request_reference (reference_number), UNIQUE INDEX uk_pass_request_open (open_marker), UNIQUE INDEX uk_pass_request_grant (credit_grant_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
            $this->addSql('ALTER TABLE payment_profile ADD CONSTRAINT FK_981EA4E541807E1D FOREIGN KEY (teacher_id) REFERENCES teacher (id) ON DELETE CASCADE');
            $this->addSql('ALTER TABLE course_pass_price ADD CONSTRAINT FK_8F5405A9591CC992 FOREIGN KEY (course_id) REFERENCES course (id) ON DELETE CASCADE');
            $this->addSql('ALTER TABLE statement_import ADD CONSTRAINT FK_A47FB79341807E1D FOREIGN KEY (teacher_id) REFERENCES teacher (id) ON DELETE CASCADE');
            $this->addSql('ALTER TABLE bank_payment ADD CONSTRAINT FK_43BCECA341807E1D FOREIGN KEY (teacher_id) REFERENCES teacher (id) ON DELETE CASCADE');
            $this->addSql('ALTER TABLE bank_payment ADD CONSTRAINT FK_43BCECA3B6A263D9 FOREIGN KEY (import_id) REFERENCES statement_import (id) ON DELETE CASCADE');
            $this->addSql('ALTER TABLE bank_payment ADD CONSTRAINT FK_43BCECA37DA17654 FOREIGN KEY (suggested_enrollment_id) REFERENCES enrollment (id) ON DELETE SET NULL');
            $this->addSql('ALTER TABLE pass_request ADD CONSTRAINT FK_30687E638F7DB25B FOREIGN KEY (enrollment_id) REFERENCES enrollment (id) ON DELETE CASCADE');
            $this->addSql('ALTER TABLE pass_request ADD CONSTRAINT FK_30687E634C3A3BB FOREIGN KEY (payment_id) REFERENCES bank_payment (id) ON DELETE SET NULL');
            $this->addSql('ALTER TABLE pass_request ADD CONSTRAINT FK_30687E63F7E730CD FOREIGN KEY (credit_grant_id) REFERENCES credit_grant (id) ON DELETE SET NULL');

            return;
        }

        $this->abortIf(true, 'SQLite or MariaDB/MySQL only');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE pass_request');
        $this->addSql('DROP TABLE bank_payment');
        $this->addSql('DROP TABLE statement_import');
        $this->addSql('DROP TABLE course_pass_price');
        $this->addSql('DROP TABLE payment_profile');
    }

    /**
     * DDL auto-commits on MySQL-family platforms, so a transaction there would only pretend.
     */
    public function isTransactional(): bool
    {
        return !$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
    }
}
