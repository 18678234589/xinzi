<?php
/**
 * 监委会匿名投票：任一监委发起（标题 + 2~8 个选项），三位监委一人一票，结果只显示每个选项的票数。
 * 匿名做法：投票人表只记“谁投过”（带每次投票独立盐值的哈希，没有选项、没有时间），选票表只记“投了哪个选项”（没有人、没有时间），
 * 两张表之间没有可以连起来的字段；同一人不能重复投票。全部投完或发起人手动结束后才公布结果。
 */
function pgp_ensure()
{
    db()->exec("CREATE TABLE IF NOT EXISTS project_governance_polls (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        title VARCHAR(200) NOT NULL,
        options_json TEXT NOT NULL,
        salt CHAR(32) NOT NULL,
        status ENUM('open','closed') NOT NULL DEFAULT 'open',
        created_by_employee_id INT UNSIGNED NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        closed_at DATETIME NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    db()->exec("CREATE TABLE IF NOT EXISTS project_governance_poll_voters (
        poll_id INT UNSIGNED NOT NULL,
        voter_hash CHAR(64) NOT NULL,
        PRIMARY KEY (poll_id, voter_hash)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    db()->exec("CREATE TABLE IF NOT EXISTS project_governance_poll_ballots (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        poll_id INT UNSIGNED NOT NULL,
        option_idx TINYINT UNSIGNED NOT NULL,
        KEY idx_poll (poll_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function pgp_voter_hash($poll, $employeeId)
{
    return hash_hmac('sha256', (int)$poll['id'] . '|' . (int)$employeeId, (string)$poll['salt']);
}

/** 有投票资格的人数：启用中的监委会成员。 */
function pgp_eligible_count()
{
    return (int)db()->query("SELECT COUNT(*) FROM project_governance_members WHERE governance_role='committee' AND is_active=1")->fetchColumn();
}

function pgp_create($actor, $title, array $options)
{
    $title = trim((string)$title);
    $clean = [];
    foreach ($options as $o) { $o = trim((string)$o); if ($o !== '' && !in_array($o, $clean, true)) $clean[] = mb_substr($o, 0, 60); }
    if ($title === '' || mb_strlen($title) > 200) throw new RuntimeException('请填写不超过 200 字的投票标题');
    if (count($clean) < 2 || count($clean) > 8) throw new RuntimeException('选项需要 2 到 8 个，不能重复');
    pgp_ensure();
    db()->prepare('INSERT INTO project_governance_polls (title,options_json,salt,created_by_employee_id) VALUES (?,?,?,?)')
        ->execute([$title, json_encode($clean, JSON_UNESCAPED_UNICODE), bin2hex(random_bytes(16)), (int)$actor['employee_id']]);
    $id = (int)db()->lastInsertId();
    ps_audit('governance_poll', $id, 'create', $actor, ['title' => $title, 'options' => count($clean)]); // 审计只记发起，不记任何投票
    return $id;
}

function pgp_vote($actor, $pollId, $optionIdx)
{
    pgp_ensure();
    db()->beginTransaction();
    try {
        $q = db()->prepare('SELECT * FROM project_governance_polls WHERE id=? FOR UPDATE');
        $q->execute([(int)$pollId]);
        $poll = $q->fetch();
        if (!$poll || $poll['status'] !== 'open') throw new RuntimeException('这场投票不存在或已结束');
        $options = json_decode($poll['options_json'], true) ?: [];
        if (!isset($options[(int)$optionIdx])) throw new RuntimeException('请选择有效的选项');
        $ins = db()->prepare('INSERT IGNORE INTO project_governance_poll_voters (poll_id,voter_hash) VALUES (?,?)');
        $ins->execute([(int)$poll['id'], pgp_voter_hash($poll, $actor['employee_id'])]);
        if (!$ins->rowCount()) throw new RuntimeException('你已经投过票，匿名投票不能修改');
        db()->prepare('INSERT INTO project_governance_poll_ballots (poll_id,option_idx) VALUES (?,?)')->execute([(int)$poll['id'], (int)$optionIdx]);
        $cnt = db()->prepare('SELECT COUNT(*) FROM project_governance_poll_voters WHERE poll_id=?');
        $cnt->execute([(int)$poll['id']]);
        if ((int)$cnt->fetchColumn() >= pgp_eligible_count()) db()->prepare("UPDATE project_governance_polls SET status='closed',closed_at=NOW() WHERE id=?")->execute([(int)$poll['id']]);
        db()->commit();
    } catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); throw $e; }
}

function pgp_close($actor, $pollId)
{
    pgp_ensure();
    $q = db()->prepare("UPDATE project_governance_polls SET status='closed',closed_at=NOW() WHERE id=? AND status='open' AND created_by_employee_id=?");
    $q->execute([(int)$pollId, (int)$actor['employee_id']]);
    if (!$q->rowCount()) throw new RuntimeException('只有发起人可以提前结束进行中的投票');
    ps_audit('governance_poll', (int)$pollId, 'close', $actor, []);
}

/** 最近 10 场：每场的选项、已投人数、本人是否已投；结束后才带每个选项的票数。 */
function pgp_list($employeeId)
{
    pgp_ensure();
    $out = [];
    foreach (db()->query('SELECT p.*,e.name AS creator FROM project_governance_polls p JOIN employees e ON e.id=p.created_by_employee_id ORDER BY p.id DESC LIMIT 10')->fetchAll() as $p) {
        $p['options'] = json_decode($p['options_json'], true) ?: [];
        $n = db()->prepare('SELECT COUNT(*) FROM project_governance_poll_voters WHERE poll_id=?'); $n->execute([(int)$p['id']]);
        $p['voted'] = (int)$n->fetchColumn();
        $h = db()->prepare('SELECT COUNT(*) FROM project_governance_poll_voters WHERE poll_id=? AND voter_hash=?'); $h->execute([(int)$p['id'], pgp_voter_hash($p, $employeeId)]);
        $p['mine_voted'] = (int)$h->fetchColumn() > 0;
        $p['counts'] = null;
        if ($p['status'] === 'closed') {
            $p['counts'] = array_fill(0, count($p['options']), 0);
            $c = db()->prepare('SELECT option_idx,COUNT(*) n FROM project_governance_poll_ballots WHERE poll_id=? GROUP BY option_idx'); $c->execute([(int)$p['id']]);
            foreach ($c->fetchAll() as $r) if (isset($p['counts'][(int)$r['option_idx']])) $p['counts'][(int)$r['option_idx']] = (int)$r['n'];
        }
        $out[] = $p;
    }
    return $out;
}
