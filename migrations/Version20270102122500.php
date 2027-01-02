<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270102122500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create Manager Mode lineup tables (fantasy_team_lineup, fantasy_team_lineup_slot).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE fantasy_team_lineup (id INT AUTO_INCREMENT NOT NULL, fantasy_team_id INT NOT NULL, round_id INT NOT NULL, captain_id INT DEFAULT NULL, vice_captain_id INT DEFAULT NULL, game_plan VARCHAR(20) NOT NULL, locked_at DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\', round_points INT DEFAULT NULL, optimal_points INT DEFAULT NULL, manager_iq NUMERIC(5, 1) DEFAULT NULL, UNIQUE INDEX uniq_fantasy_lineup_team_round (fantasy_team_id, round_id), INDEX IDX_FANTASY_LINEUP_TEAM (fantasy_team_id), INDEX IDX_FANTASY_LINEUP_ROUND (round_id), INDEX IDX_FANTASY_LINEUP_CAPTAIN (captain_id), INDEX IDX_FANTASY_LINEUP_VICE (vice_captain_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('CREATE TABLE fantasy_team_lineup_slot (id INT AUTO_INCREMENT NOT NULL, lineup_id INT NOT NULL, fantasy_player_id INT NOT NULL, is_starter TINYINT(1) NOT NULL, bench_order SMALLINT DEFAULT NULL, UNIQUE INDEX uniq_fantasy_lineup_slot_player (lineup_id, fantasy_player_id), INDEX IDX_FANTASY_LSLOT_LINEUP (lineup_id), INDEX IDX_FANTASY_LSLOT_PLAYER (fantasy_player_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');

        $this->addSql('ALTER TABLE fantasy_team_lineup ADD CONSTRAINT FK_FANTASY_LINEUP_TEAM FOREIGN KEY (fantasy_team_id) REFERENCES fantasy_team (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE fantasy_team_lineup ADD CONSTRAINT FK_FANTASY_LINEUP_ROUND FOREIGN KEY (round_id) REFERENCES fantasy_round (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE fantasy_team_lineup ADD CONSTRAINT FK_FANTASY_LINEUP_CAPTAIN FOREIGN KEY (captain_id) REFERENCES fantasy_player (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE fantasy_team_lineup ADD CONSTRAINT FK_FANTASY_LINEUP_VICE FOREIGN KEY (vice_captain_id) REFERENCES fantasy_player (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE fantasy_team_lineup_slot ADD CONSTRAINT FK_FANTASY_LSLOT_LINEUP FOREIGN KEY (lineup_id) REFERENCES fantasy_team_lineup (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE fantasy_team_lineup_slot ADD CONSTRAINT FK_FANTASY_LSLOT_PLAYER FOREIGN KEY (fantasy_player_id) REFERENCES fantasy_player (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE fantasy_team_lineup_slot DROP FOREIGN KEY FK_FANTASY_LSLOT_LINEUP');
        $this->addSql('ALTER TABLE fantasy_team_lineup_slot DROP FOREIGN KEY FK_FANTASY_LSLOT_PLAYER');
        $this->addSql('ALTER TABLE fantasy_team_lineup DROP FOREIGN KEY FK_FANTASY_LINEUP_TEAM');
        $this->addSql('ALTER TABLE fantasy_team_lineup DROP FOREIGN KEY FK_FANTASY_LINEUP_ROUND');
        $this->addSql('ALTER TABLE fantasy_team_lineup DROP FOREIGN KEY FK_FANTASY_LINEUP_CAPTAIN');
        $this->addSql('ALTER TABLE fantasy_team_lineup DROP FOREIGN KEY FK_FANTASY_LINEUP_VICE');
        $this->addSql('DROP TABLE fantasy_team_lineup_slot');
        $this->addSql('DROP TABLE fantasy_team_lineup');
    }
}
