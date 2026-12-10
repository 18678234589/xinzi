<?php
require_once __DIR__ . '/../includes/ProjectGovernance.php';
require_once __DIR__ . '/../includes/governance/anon_poll.php';
[$actor,$member] = pg_require_member();
if ($member['governance_role'] !== 'committee') { http_response_code(403); exit('换届投票仅监委会成员可见'); }
pg_sync_election_notices();
$error=''; $success='';
$chairs=db()->query("SELECT m.employee_id,e.name FROM project_governance_members m JOIN employees e ON e.id=m.employee_id WHERE m.governance_role='chair' AND m.is_active=1 ORDER BY e.id")->fetchAll();
$chairIds=array_map('intval',array_column($chairs,'employee_id'));
if ($_SERVER['REQUEST_METHOD']==='POST' && strpos((string)($_POST['action']??''),'poll_')===0) { // 匿名投票：建表是 DDL，不能放进下面的事务里
    ps_check_csrf();
    try {
        $pa=(string)$_POST['action'];
        if ($pa==='poll_create') { pgp_create($actor,(string)($_POST['title']??''),preg_split('/\R/u',(string)($_POST['options']??''))); $_SESSION['pgp_flash']='匿名投票已发起，三位监委现在可以投票。'; }
        elseif ($pa==='poll_vote') { pgp_vote($actor,(int)($_POST['poll_id']??0),(int)($_POST['option_idx']??-1)); $_SESSION['pgp_flash']='你的匿名票已记录，无法查到是谁投的。'; }
        elseif ($pa==='poll_close') { pgp_close($actor,(int)($_POST['poll_id']??0)); $_SESSION['pgp_flash']='投票已结束，结果已公布。'; }
        else throw new RuntimeException('操作无效');
        header('Location: '.BASE_URL.'/project/governance_election.php#anon'); exit;
    } catch (Throwable $e) { $error=$e->getMessage(); }
} elseif ($_SERVER['REQUEST_METHOD']==='POST') {
    ps_check_csrf();
    try {
        $action=(string)($_POST['action']??'');
        $id=(int)($_POST['election_id']??0);
        db()->beginTransaction();
        $q=db()->prepare('SELECT el.*,r.chair_employee_id,r.start_date,r.end_date FROM project_governance_elections el JOIN project_governance_rotations r ON r.id=el.rotation_id WHERE el.id=? FOR UPDATE');
        $q->execute([$id]);
        $election=$q->fetch();
        if (!$election) throw new RuntimeException('投票提醒不存在');
        if ($action==='open') {
            if ($election['status']!=='reminder') throw new RuntimeException('本次投票已发起');
            db()->prepare("UPDATE project_governance_elections SET status='voting',opened_by_employee_id=?,opened_at=NOW() WHERE id=?")
                ->execute([(int)$actor['employee_id'],$id]);
            ps_audit('governance_election',$id,'open_vote',$actor,['deadline'=>$election['deadline_date']]);
            $success='换届投票已发起，三位监委会成员现在可以选择候选人。';
        } elseif ($action==='vote') {
            if ($election['status']!=='voting') throw new RuntimeException('投票尚未开始或已结束');
            $candidate=(int)($_POST['candidate_employee_id']??0);
            if (!in_array($candidate,$chairIds,true)) throw new RuntimeException('请选择在任候选名单中的轮值董事长');
            db()->prepare('INSERT INTO project_governance_votes (election_id,voter_employee_id,candidate_employee_id) VALUES (?,?,?) ON DUPLICATE KEY UPDATE candidate_employee_id=VALUES(candidate_employee_id),voted_at=NOW()')
                ->execute([$id,(int)$actor['employee_id'],$candidate]);
            ps_audit('governance_election',$id,'cast_vote',$actor,['candidate_employee_id'=>$candidate]);
            $tally=db()->prepare('SELECT candidate_employee_id,COUNT(*) AS votes FROM project_governance_votes WHERE election_id=? GROUP BY candidate_employee_id ORDER BY votes DESC,candidate_employee_id');
            $tally->execute([$id]);
            $counts=$tally->fetchAll();
            if ($counts && (int)$counts[0]['votes']>=2) {
                $winner=(int)$counts[0]['candidate_employee_id'];
                $nextStart=(new DateTimeImmutable($election['deadline_date']))->modify('+1 day')->format('Y-m-d');
                $nextEnd=(new DateTimeImmutable($nextStart))->modify('+3 months -1 day')->format('Y-m-d');
                $overlap=db()->prepare('SELECT id FROM project_governance_rotations WHERE id<>? AND start_date<=? AND (end_date IS NULL OR end_date>=?) LIMIT 1 FOR UPDATE');
                $overlap->execute([(int)$election['rotation_id'],$nextEnd,$nextStart]);
                if ($overlap->fetchColumn()) throw new RuntimeException('下一任轮值日期已被占用，先联系财务核对排期');
                if ($election['end_date']===null) db()->prepare('UPDATE project_governance_rotations SET end_date=? WHERE id=?')->execute([$election['deadline_date'],(int)$election['rotation_id']]);
                db()->prepare('INSERT INTO project_governance_rotations (chair_employee_id,start_date,end_date,note,created_by_employee_id) VALUES (?,?,?,?,?)')
                    ->execute([$winner,$nextStart,$nextEnd,'监委会换届投票获得至少 2 票',(int)$actor['employee_id']]);
                db()->prepare("UPDATE project_governance_elections SET status='closed',elected_employee_id=?,closed_at=NOW() WHERE id=?")
                    ->execute([$winner,$id]);
                ps_audit('governance_election',$id,'elect',$actor,['winner_employee_id'=>$winner,'votes'=>(int)$counts[0]['votes'],'next_start'=>$nextStart,'next_end'=>$nextEnd]);
                $success='已有至少两票一致，新任轮值期已自动登记。';
            } else $success='投票已记录；达到两票一致后自动登记下一任轮值期。';
        } else throw new RuntimeException('操作无效');
        db()->commit();
    } catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); $error=$e->getMessage(); }
}
$list=db()->query('SELECT el.*,r.start_date,r.end_date,r.chair_employee_id,e.name AS chair_name,w.name AS winner_name FROM project_governance_elections el JOIN project_governance_rotations r ON r.id=el.rotation_id JOIN employees e ON e.id=r.chair_employee_id LEFT JOIN employees w ON w.id=el.elected_employee_id ORDER BY el.id DESC LIMIT 20')->fetchAll();
$votes=[];
if ($list) {
    $ids=implode(',',array_map('intval',array_column($list,'id')));
    foreach (db()->query('SELECT election_id,voter_employee_id,candidate_employee_id FROM project_governance_votes WHERE election_id IN ('.$ids.')')->fetchAll() as $v) $votes[(int)$v['election_id']][(int)$v['voter_employee_id']]=(int)$v['candidate_employee_id'];
}
$pgpFlash=$_SESSION['pgp_flash']??''; unset($_SESSION['pgp_flash']);
$polls=pgp_list((int)$actor['employee_id']); $pgpTotal=pgp_eligible_count();
// 往届结果说明（按投票编号）
$roundNotes=[1=>'本轮投票候选人：石凯新、闫泸琪、谢文婷。当选：石凯新（2026-12-15 至 2027-03-14 当值）。'];
$page_title='换届投票提醒';
include __DIR__ . '/../includes/header.php';
?>
<div class="governance-page"><section class="governance-hero"><div><span class="governance-kicker">CO-CREATION / ROTATION</span><h1>换届投票</h1><p>轮值期满前 7 天，系统给监委会生成提醒。任一监委发起投票；三人一人一票，候选人获得至少两票后，自动登记下一届三个月任期。</p></div><span class="governance-role">仅监委会可见</span></section>
<nav class="governance-tabs"><a href="<?php echo BASE_URL; ?>/project/governance_ideas.php">三天脑洞</a><a class="active" href="<?php echo BASE_URL; ?>/project/governance_election.php">换届投票</a><a href="<?php echo BASE_URL; ?>/project/rules.php?domain=governance">考核规则</a></nav>
<?php if ($error): ?><div class="alert alert-danger"><?php echo e($error); ?></div><?php endif; ?><?php if ($success): ?><div class="alert alert-success"><?php echo e($success); ?></div><?php endif; ?>
<?php if (!$list): ?><section class="governance-card"><h2>当前无需发起投票</h2><p>提醒将在本届期满前第 7 天自动出现。栾鑫本届自 2026-09-15 开始，按三个月任期到 2026-12-14；预计 2026-12-07 提醒监委会。</p></section><?php endif; ?>
<?php foreach ($list as $item): ?><section class="governance-card" style="margin-top:16px"><div class="governance-heading"><div><span class="governance-step"><?php echo e($item['status']==='closed'?'已完成':($item['status']==='voting'?'正在投票':'请发起投票')); ?></span><h2><?php echo e($item['chair_name']); ?>本届 · <?php echo e($item['start_date']); ?> — <?php echo e($item['deadline_date']); ?></h2><p class="governance-hint">提醒日期 <?php echo e($item['reminder_date']); ?>。<?php if ($item['status']==='closed'): ?>下一任：<?php echo e($item['winner_name']); ?>。<?php else: ?>当前已投 <?php echo count($votes[(int)$item['id']]??[]); ?> / 3 票。<?php endif; ?></p></div></div>
<?php if (isset($roundNotes[(int)$item['id']])): ?><div class="alert alert-info" style="margin:8px 0"><strong>说明：</strong><?php echo e($roundNotes[(int)$item['id']]); ?></div><?php endif; ?>
<?php if ($item['status']==='reminder'): ?><form method="post"><input type="hidden" name="csrf" value="<?php echo e(ps_csrf_token()); ?>"><input type="hidden" name="action" value="open"><input type="hidden" name="election_id" value="<?php echo (int)$item['id']; ?>"><button class="btn btn-success" type="submit">发起本届换届投票</button></form><?php elseif ($item['status']==='voting'): ?><form method="post" class="form-inline"><input type="hidden" name="csrf" value="<?php echo e(ps_csrf_token()); ?>"><input type="hidden" name="action" value="vote"><input type="hidden" name="election_id" value="<?php echo (int)$item['id']; ?>"><label class="mr-2">我的选择</label><select class="form-control mr-2" name="candidate_employee_id" required><option value="">选轮值董事长</option><?php foreach ($chairs as $chair): ?><option value="<?php echo (int)$chair['employee_id']; ?>" <?php echo (($votes[(int)$item['id']][(int)$actor['employee_id']]??0)===(int)$chair['employee_id'])?'selected':''; ?>><?php echo e($chair['name']); ?></option><?php endforeach; ?></select><button class="btn btn-success" type="submit">提交 / 修改我的票</button></form><?php endif; ?></section><?php endforeach; ?>
<section class="governance-card" id="anon" style="margin-top:16px"><div class="governance-heading"><div><span class="governance-step">匿名投票</span><h2>发起一场匿名投票</h2><p class="governance-hint">下一轮换届或其他需要监委会表决的事项都可以用。三位监委一人一票，投出去不能修改；系统只记录“谁已投过”和“每个选项有几票”，两者不能互相对应，谁也查不到谁投了谁。全部投完或发起人提前结束后，公布每个选项的票数。</p></div></div>
<?php if ($pgpFlash): ?><div class="alert alert-success"><?php echo e($pgpFlash); ?></div><?php endif; ?>
<form method="post"><input type="hidden" name="csrf" value="<?php echo e(ps_csrf_token()); ?>"><input type="hidden" name="action" value="poll_create">
<div class="form-group"><label>投票标题</label><input class="form-control" name="title" maxlength="200" required placeholder="例如：下一届轮值董事长（2027-03-15 起）"></div>
<div class="form-group"><label>选项（每行一个，2 到 8 个）</label><textarea class="form-control" name="options" rows="4" required placeholder="<?php echo e(implode("\n",array_column($chairs,'name'))); ?>"><?php echo e(implode("\n",array_column($chairs,'name'))); ?></textarea><small class="text-muted">默认带入现在的轮值董事长候选名单，可以增删修改。</small></div>
<button class="btn btn-success" type="submit">发起匿名投票</button></form>
<?php foreach ($polls as $pl): ?><div style="border-top:1px solid #e5eee9;margin-top:16px;padding-top:12px"><strong><?php echo e($pl['title']); ?></strong> <span class="badge badge-<?php echo $pl['status']==='open'?'success':'secondary'; ?>"><?php echo $pl['status']==='open'?'进行中':'已结束'; ?></span><div class="governance-hint">发起人 <?php echo e($pl['creator']); ?> · 已投 <?php echo (int)$pl['voted']; ?> / <?php echo (int)$pgpTotal; ?> 票</div>
<?php if ($pl['status']==='open'): ?>
<?php if ($pl['mine_voted']): ?><p class="text-muted" style="margin:8px 0">你已投票，等待其他监委。</p><?php else: ?><form method="post" style="margin-top:8px"><input type="hidden" name="csrf" value="<?php echo e(ps_csrf_token()); ?>"><input type="hidden" name="action" value="poll_vote"><input type="hidden" name="poll_id" value="<?php echo (int)$pl['id']; ?>"><?php foreach ($pl['options'] as $i=>$o): ?><label style="display:block"><input type="radio" name="option_idx" value="<?php echo (int)$i; ?>" required> <?php echo e($o); ?></label><?php endforeach; ?><button class="btn btn-success btn-sm" type="submit" onclick="return confirm('匿名票提交后不能修改，确认提交？');">匿名投票</button></form><?php endif; ?>
<?php if ((int)$pl['created_by_employee_id']===(int)$actor['employee_id']): ?><form method="post" style="margin-top:6px" onsubmit="return confirm('提前结束并公布结果？');"><input type="hidden" name="csrf" value="<?php echo e(ps_csrf_token()); ?>"><input type="hidden" name="action" value="poll_close"><input type="hidden" name="poll_id" value="<?php echo (int)$pl['id']; ?>"><button class="btn btn-outline-secondary btn-sm" type="submit">提前结束并公布</button></form><?php endif; ?>
<?php else: ?><table class="table table-sm" style="max-width:420px;margin-top:8px"><tbody><?php foreach ($pl['options'] as $i=>$o): ?><tr><td><?php echo e($o); ?></td><td><strong><?php echo (int)$pl['counts'][$i]; ?></strong> 票</td></tr><?php endforeach; ?></tbody></table><?php endif; ?></div><?php endforeach; ?>
</section>
</div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
