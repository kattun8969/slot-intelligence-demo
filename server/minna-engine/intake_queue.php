<?php
// Offline queue core. No network, WordPress writes or automatic publication.
final class MinnaIntakeQueue {
    private PDO $db;
    public function __construct(string $path) {
        $this->db = new PDO('sqlite:'.$path, null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
        $this->db->exec('PRAGMA busy_timeout=5000');
        $this->db->exec("CREATE TABLE IF NOT EXISTS jobs (
          id TEXT PRIMARY KEY, slug TEXT NOT NULL UNIQUE, hash TEXT NOT NULL,
          issue INTEGER NOT NULL, state TEXT NOT NULL, attempts INTEGER NOT NULL DEFAULT 0,
          wp_id INTEGER UNIQUE, error_code TEXT, updated INTEGER NOT NULL)");
    }
    public function accept(array $m, string $html): void {
        if (($m['schema']??null)!==1 || ($m['site']??null)!=='minna' ||
            ($m['status']??null)!=='draft' || !is_int($m['issue']??null) || $m['issue']<1 ||
            !preg_match('/^[a-z0-9][a-z0-9-]{0,89}$/D',$m['id']??'') ||
            !preg_match('/^[a-z0-9][a-z0-9-]{0,89}$/D',$m['slug']??'') ||
            strlen($html)>500000 || trim($html)==='' ||
            !hash_equals(hash('sha256',$html),$m['sha256']??'') ||
            ($m['assets']??[])!==[]) {
            throw new InvalidArgumentException('invalid_manifest');
        }
        $s=$this->db->prepare("INSERT INTO jobs(id,slug,hash,issue,state,updated) VALUES(?,?,?,?,'validated',?) ON CONFLICT(id) DO NOTHING");
        $s->execute([$m['id'],$m['slug'],$m['sha256'],$m['issue'],time()]);
        $row=$this->get($m['id']);
        if ($row['hash']!==$m['sha256'] || $row['slug']!==$m['slug'] || (int)$row['issue']!==$m['issue']) throw new RuntimeException('id_conflict');
    }
    public function get(string $id): array {
        $s=$this->db->prepare('SELECT * FROM jobs WHERE id=?');$s->execute([$id]);
        $r=$s->fetch(PDO::FETCH_ASSOC);if (!$r) throw new RuntimeException('unknown_job');return $r;
    }
    public function claim(string $id): bool {
        $s=$this->db->prepare("UPDATE jobs SET state='writing',attempts=attempts+1,updated=? WHERE id=? AND state='validated' AND attempts<3");
        $s->execute([time(),$id]);return $s->rowCount()===1;
    }
    // Ambiguous remote outcomes are never automatically retried.
    public function uncertain(string $id): void {
        $this->transition($id,'writing','reconcile',null,'remote_outcome_unknown');
    }
    public function draftConfirmed(string $id,int $wpId): void {
        if($wpId<1) throw new InvalidArgumentException('invalid_wp_id');
        $this->transition($id,'writing','drafted',$wpId,null);
    }
    private function transition(string $id,string $from,string $to,?int $wpId,?string $error): void {
        $s=$this->db->prepare('UPDATE jobs SET state=?,wp_id=?,error_code=?,updated=? WHERE id=? AND state=?');
        $s->execute([$to,$wpId,$error,time(),$id,$from]);
        if($s->rowCount()!==1) throw new RuntimeException('invalid_transition');
    }
}
