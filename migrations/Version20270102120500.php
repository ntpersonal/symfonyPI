<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270102120500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create Fantasy Premier League tables (fantasy_player, fantasy_round, fantasy_team, fantasy_team_player, fantasy_player_point).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE fantasy_player (id INT AUTO_INCREMENT NOT NULL, team_id INT DEFAULT NULL, api_player_key VARCHAR(64) NOT NULL, name VARCHAR(180) NOT NULL, position VARCHAR(10) NOT NULL, team_name VARCHAR(150) NOT NULL, price NUMERIC(4, 1) NOT NULL, photo VARCHAR(255) DEFAULT NULL, INDEX IDX_FANTASY_PLAYER_TEAM (team_id), UNIQUE INDEX uniq_fantasy_player_api_key (api_player_key), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('CREATE TABLE fantasy_round (id INT AUTO_INCREMENT NOT NULL, tournoi_id INT DEFAULT NULL, name VARCHAR(80) NOT NULL, lock_at DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', is_scored TINYINT(1) NOT NULL, INDEX IDX_FANTASY_ROUND_TOURNOI (tournoi_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('CREATE TABLE fantasy_team (id INT AUTO_INCREMENT NOT NULL, user_id INT NOT NULL, captain_id INT DEFAULT NULL, name VARCHAR(120) NOT NULL, budget_remaining NUMERIC(5, 1) NOT NULL, total_points INT NOT NULL, UNIQUE INDEX uniq_fantasy_team_user (user_id), INDEX IDX_FANTASY_TEAM_CAPTAIN (captain_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('CREATE TABLE fantasy_team_player (id INT AUTO_INCREMENT NOT NULL, fantasy_team_id INT NOT NULL, fantasy_player_id INT NOT NULL, position_slot VARCHAR(10) NOT NULL, INDEX IDX_FANTASY_TP_TEAM (fantasy_team_id), INDEX IDX_FANTASY_TP_PLAYER (fantasy_player_id), UNIQUE INDEX uniq_fantasy_team_player (fantasy_team_id, fantasy_player_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('CREATE TABLE fantasy_player_point (id INT AUTO_INCREMENT NOT NULL, round_id INT NOT NULL, fantasy_player_id INT NOT NULL, api_match_id VARCHAR(64) NOT NULL, points INT NOT NULL, breakdown JSON DEFAULT NULL, INDEX IDX_FANTASY_PP_ROUND (round_id), INDEX IDX_FANTASY_PP_PLAYER (fantasy_player_id), UNIQUE INDEX uniq_fantasy_round_player_match (round_id, fantasy_player_id, api_match_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');

        $this->addSql('ALTER TABLE fantasy_player ADD CONSTRAINT FK_FANTASY_PLAYER_TEAM FOREIGN KEY (team_id) REFERENCES team (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE fantasy_round ADD CONSTRAINT FK_FANTASY_ROUND_TOURNOI FOREIGN KEY (tournoi_id) REFERENCES tournoi (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE fantasy_team ADD CONSTRAINT FK_FANTASY_TEAM_USER FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE fantasy_team ADD CONSTRAINT FK_FANTASY_TEAM_CAPTAIN FOREIGN KEY (captain_id) REFERENCES fantasy_player (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE fantasy_team_player ADD CONSTRAINT FK_FANTASY_TP_TEAM FOREIGN KEY (fantasy_team_id) REFERENCES fantasy_team (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE fantasy_team_player ADD CONSTRAINT FK_FANTASY_TP_PLAYER FOREIGN KEY (fantasy_player_id) REFERENCES fantasy_player (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE fantasy_player_point ADD CONSTRAINT FK_FANTASY_PP_ROUND FOREIGN KEY (round_id) REFERENCES fantasy_round (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE fantasy_player_point ADD CONSTRAINT FK_FANTASY_PP_PLAYER FOREIGN KEY (fantasy_player_id) REFERENCES fantasy_player (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE fantasy_player_point DROP FOREIGN KEY FK_FANTASY_PP_ROUND');
        $this->addSql('ALTER TABLE fantasy_player_point DROP FOREIGN KEY FK_FANTASY_PP_PLAYER');
        $this->addSql('ALTER TABLE fantasy_team_player DROP FOREIGN KEY FK_FANTASY_TP_TEAM');
        $this->addSql('ALTER TABLE fantasy_team_player DROP FOREIGN KEY FK_FANTASY_TP_PLAYER');
        $this->addSql('ALTER TABLE fantasy_team DROP FOREIGN KEY FK_FANTASY_TEAM_USER');
        $this->addSql('ALTER TABLE fantasy_team DROP FOREIGN KEY FK_FANTASY_TEAM_CAPTAIN');
        $this->addSql('ALTER TABLE fantasy_round DROP FOREIGN KEY FK_FANTASY_ROUND_TOURNOI');
        $this->addSql('ALTER TABLE fantasy_player DROP FOREIGN KEY FK_FANTASY_PLAYER_TEAM');
        $this->addSql('DROP TABLE fantasy_player_point');
        $this->addSql('DROP TABLE fantasy_team_player');
        $this->addSql('DROP TABLE fantasy_team');
        $this->addSql('DROP TABLE fantasy_round');
        $this->addSql('DROP TABLE fantasy_player');
    }
}
