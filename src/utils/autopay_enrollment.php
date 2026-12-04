<?php
declare(strict_types=1);
require_once __DIR__.'/autopay_beta.php';
require_once __DIR__.'/audit.php';

const PA_AUTOPAY_CONSENT_VERSION='2026-12-terms-v5';

function pa_autopay_management_context(PDO $pdo,string $token):array {
    if(!preg_match('/^[a-f0-9]{64}$/D',$token))throw new DomainException('This management link is unavailable.');
    $s=$pdo->prepare('SELECT a.contract_id,c.id,c.name,c.email FROM autopay_enrollments a JOIN clients c ON c.id=a.client_id WHERE a.management_token=? AND a.installation_id=? AND a.processor_account_id=?');$s->execute([$token,getenv('AUTOPAY_INSTALLATION_ID'),getenv('AUTOPAY_STRIPE_ACCOUNT_ID')]);$row=$s->fetch(PDO::FETCH_ASSOC);
    if(!$row||!filter_var($row['email'],FILTER_VALIDATE_EMAIL))throw new DomainException('This management link is unavailable.');
    return ['client'=>['id'=>(int)$row['id'],'name'=>$row['name'],'email'=>$row['email']],'contract_id'=>(int)($row['contract_id']??0)];
}

function pa_autopay_context(PDO $pdo,string $token): array {
    $s=$pdo->prepare('SELECT * FROM public_links WHERE token=? AND revoked=0 AND (expires_at IS NULL OR expires_at>NOW())');$s->execute([$token]);$link=$s->fetch(PDO::FETCH_ASSOC);
    if (!$link || !in_array($link['document_type'],['invoice','contract','project_invoice'],true)) throw new DomainException('This document link is unavailable.');
    $table=['invoice'=>'invoices','contract'=>'contracts','project_invoice'=>'project_invoices'][$link['document_type']];
    $s=$pdo->prepare("SELECT * FROM $table WHERE id=?");$s->execute([$link['document_id']]);$doc=$s->fetch(PDO::FETCH_ASSOC);
    if (!$doc || in_array($doc['status'],['void','cancelled','canceled'],true) || (!empty($link['expire_when_paid']) && $doc['status']==='paid') || ($link['document_type']==='invoice' && ($doc['recipient_presentation_mode']??'named')==='general')) throw new DomainException('This document link is unavailable.');
    $s=$pdo->prepare('SELECT id,name,email FROM clients WHERE id=?');$s->execute([$doc['client_id']??$doc['primary_client_id']??0]);$client=$s->fetch(PDO::FETCH_ASSOC);
    if (!$client || !filter_var($client['email'],FILTER_VALIDATE_EMAIL)) throw new DomainException('A valid client email is required.');
    $contractId=$link['document_type']==='contract'?(int)$doc['id']:(int)($doc['contract_id']??0);
    $s=$pdo->prepare('SELECT id FROM contracts WHERE id=? AND client_id=? AND contract_type="long_term" AND status NOT IN ("cancelled","completed")');$s->execute([$contractId,$client['id']]);
    return ['client'=>$client,'contract_id'=>(int)($s->fetchColumn()?:0)];
}

function pa_autopay_authority(array $client,array $session): bool {
    $proof=$session['autopay_verified']??[];
    return (int)($proof['client_id']??0)===(int)$client['id'] && ($proof['email']??'')===$client['email'] && (int)($proof['until']??0)>time();
}

function pa_autopay_send_code(PDO $pdo,array $client,string $sessionId,callable $sender): int {
    $pdo->beginTransaction();
    try {
        $s=$pdo->prepare('SELECT id FROM clients WHERE id=? FOR UPDATE');$s->execute([$client['id']]);
        $s=$pdo->prepare('SELECT COUNT(*) FROM autopay_email_challenges WHERE client_id=? AND created_at>DATE_SUB(NOW(),INTERVAL 15 MINUTE)');$s->execute([$client['id']]);
        if ((int)$s->fetchColumn()>=3) throw new DomainException('Please wait before requesting another verification code.');
        $code=(string)random_int(10000000,99999999);
        $pdo->prepare('INSERT INTO autopay_email_challenges(client_id,email,session_hash,code_hash,expires_at) VALUES (?,?,?,?,DATE_ADD(NOW(),INTERVAL 10 MINUTE))')->execute([$client['id'],$client['email'],hash('sha256',$sessionId),password_hash($code,PASSWORD_DEFAULT)]);
        $id=(int)$pdo->lastInsertId();$pdo->commit();
        $sender($client['email'],$code);
        return $id;
    } catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}

function pa_autopay_verify_code(PDO $pdo,array $client,int $id,string $code,string $sessionId): bool {
    $pdo->beginTransaction();
    try {
        $s=$pdo->prepare('SELECT * FROM autopay_email_challenges WHERE id=? FOR UPDATE');$s->execute([$id]);$row=$s->fetch(PDO::FETCH_ASSOC);
        if (!$row || (int)$row['client_id']!==(int)$client['id'] || $row['email']!==$client['email'] || !hash_equals($row['session_hash'],hash('sha256',$sessionId)) || $row['consumed_at'] || strtotime($row['expires_at'])<=time() || (int)$row['attempts']>=5){$pdo->rollBack();return false;}
        $valid=password_verify($code,$row['code_hash']);
        $pdo->prepare('UPDATE autopay_email_challenges SET attempts=attempts+1,consumed_at=IF(?,NOW(),NULL) WHERE id=?')->execute([(int)$valid,$id]);$pdo->commit();return $valid;
    } catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}

/** Who the client is authorizing, and how to reach them without the website. */
function pa_autopay_business(array $config): array
{
    $name='';
    // The payee must be the business, never the software's default brand.
    foreach(['from_company','from_name','brand_name'] as $key){$name=trim((string)($config[$key]??''));if($name!=='' && $name!=='Project Alpha')break;$name='';}
    $contact=array_values(array_filter([trim((string)($config['from_email']??'')),trim((string)($config['from_phone']??''))],'strlen'));
    return ['name'=>$name!==''?$name:'the business','contact'=>implode(' or ',$contact)];
}

/** The authorization the client agrees to. Nacha and Reg E want the payee, amount basis, timing and how to revoke. */
function pa_autopay_consent_terms(array $config=[]): string
{
    $business=pa_autopay_business($config);
    $reach=$business['contact']!==''?', or by contacting '.$business['name'].' at '.$business['contact']:', or by contacting '.$business['name'];
    return 'I authorize '.$business['name'].' to charge the payment method I save with Stripe for the balance due on each future finalized invoice in the scope I selected, until I turn AutoPay off. '
        .'Before each charge, an invoice email will show the amount, the payment method and the scheduled date. It is sent at least 10 calendar days before the charge, and no charge is made before the invoice due date. '
        .'From that email I may skip that payment, or question the invoice to hold it. '
        .'I may turn off AutoPay at any time with the Manage AutoPay link in any AutoPay email or on my invoice page'.$reach.'. '
        .'Turning it off stops every payment not yet submitted to Stripe; a payment already submitted may still complete. '
        .'For a bank account, I may also ask my bank to stop a payment at least 3 business days before it is scheduled.';
}

/** Email the client a record of an AutoPay change. Never blocks or undoes the change itself. */
function pa_autopay_notify_change(array $client,string $subject,string $message,array $config,?callable $sender=null): void
{
    try{
        $business=pa_autopay_business($config);$e=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');
        if($sender===null){require_once __DIR__.'/../services/EmailService.php';$sender=[EmailService::class,'sendEmail'];}
        $body='<p>Hello '.$e($client['name']??'').',</p><p>'.$e($message).'</p><p>Questions? Contact '.$e($business['name']).($business['contact']!==''?' at '.$e($business['contact']):'').'.</p>';
        [$ok]=$sender((string)$client['email'],$subject,$body);
        if(!$ok)error_log('[autopay] Change confirmation was not delivered.');
    }catch(Throwable $error){error_log('[autopay] Change confirmation was not delivered.');}
}

/**
 * Detach saved payment methods that no authorization or unfinished payment still uses.
 * Runs from cron; failures stay for the next run. Returns how many were detached.
 */
function pa_autopay_detach_unused_methods(PDO $pdo,array $config,?callable $transport=null,int $limit=25): int
{
    if(!pa_autopay_context_enabled($config))return 0;
    require_once __DIR__.'/invoice_lifecycle.php';
    if(!invoice_table_has_column($pdo,'autopay_enrollments','payment_method_detached_at'))return 0;
    $s=$pdo->prepare('SELECT a.payment_method_id FROM autopay_enrollments a WHERE a.status="revoked" AND a.payment_method_id IS NOT NULL AND a.payment_method_id<>"" AND a.payment_method_detached_at IS NULL
        AND a.livemode='.pa_autopay_livemode_flag().' AND a.installation_id=? AND a.processor_account_id=?
        AND NOT EXISTS (SELECT 1 FROM autopay_enrollments b WHERE b.payment_method_id=a.payment_method_id AND b.status IN ("pending","active"))
        AND NOT EXISTS (SELECT 1 FROM autopay_collections c WHERE BINARY c.payment_method_id=BINARY a.payment_method_id AND (c.state IN ("pending","processing","requires_action","held") OR c.financial_hold=1))
        GROUP BY a.payment_method_id ORDER BY MAX(a.revoked_at) DESC LIMIT '.max(1,min(100,$limit)));
    $s->execute([(string)getenv('AUTOPAY_INSTALLATION_ID'),(string)getenv('AUTOPAY_STRIPE_ACCOUNT_ID')]);
    if($transport===null){require_once __DIR__.'/../services/StripeService.php';$stripe=StripeService::fromAppConfig($config);if(!$stripe)return 0;$transport=fn($method,$endpoint,$data,$key)=>$stripe->autoPayRequest($method,$endpoint,$data,$key);}
    // shortcut: newest revocations first, so a method Stripe keeps rejecting never blocks new ones; it is retried each run.
    $done=0;
    foreach($s->fetchAll(PDO::FETCH_COLUMN) as $method){
        try{
            $result=$transport('POST','payment_methods/'.rawurlencode((string)$method).'/detach',[],'pa-autopay-detach-'.hash('sha256',(string)$method));
            if(($result['id']??'')!==$method)throw new RuntimeException('Unexpected detach response.');
        }catch(Throwable $error){
            // Already detached in Stripe counts as done; anything else is retried next run.
            if(!str_contains($error->getMessage(),'not attached') && !str_contains($error->getMessage(),'No such PaymentMethod'))continue;
        }
        $pdo->prepare('UPDATE autopay_enrollments SET payment_method_detached_at=NOW() WHERE payment_method_id=? AND status="revoked" AND payment_method_detached_at IS NULL')->execute([$method]);
        $done++;
    }
    return $done;
}

function pa_autopay_enroll(PDO $pdo,array $context,array $session,array $input,array $config,callable $transport): array {
    if (!pa_autopay_enabled($config) || !pa_autopay_authority($context['client'],$session)) throw new DomainException('Verify your email before managing AutoPay.');
    $scope = (string)($input['scope'] ?? '');
    $contractId = $scope === 'agreement' ? (int)($context['contract_id'] ?? 0) : null;
    if (!in_array($scope, ['agreement', 'business'], true) || empty($input['consent'])
        || ($scope === 'agreement' && !$contractId) || ($scope === 'business' && empty($input['business_consent']))) {
        throw new DomainException('Choose which future invoices AutoPay covers and confirm your authorization.');
    }
    $method=(string)($input['method_type']??'us_bank_account');if(!in_array($method,['card','us_bank_account'],true))throw new DomainException('Choose card or US bank account.');
    $client=$context['client'];$installation=(string)getenv('AUTOPAY_INSTALLATION_ID');$account=(string)getenv('AUTOPAY_STRIPE_ACCOUNT_ID');
    $base=rtrim((string)($config['app_host']??$config['base_url']??''),'/');
    if($base!==''&&!str_contains($base,'://'))$base='https://'.$base;
    if(!preg_match('#^https?://#',$base))throw new DomainException('Application URL is not configured.');
    $return=$base.'/?page=public-autopay&'.(!empty($input['review'])?'review='.rawurlencode((string)$input['review']):(!empty($input['manage'])?'manage='.rawurlencode((string)$input['manage']):'token='.rawurlencode((string)$input['token'])));
    $scopeText = $scope === 'agreement'
        ? 'Future invoices for this recurring agreement only.'
        : 'All future invoices for my client account with this business, including regular, on-demand, recurring and project invoices.';
    $consent = $scopeText . ' ' . pa_autopay_consent_terms($config);
    // Reserve consent before network I/O. Even a first-ever setup is then
    // visible to Turn off AutoPay while Stripe is handling the request.
    $pdo->beginTransaction();
    try {
        $s=$pdo->prepare('SELECT email FROM clients WHERE id=? FOR UPDATE');$s->execute([$client['id']]);
        if($s->fetchColumn()!==$client['email'])throw new DomainException('The client email changed. Verify the current email again.');
        $pdo->prepare('UPDATE autopay_enrollments SET status="revoked",revoked_at=NOW() WHERE client_id=? AND scope=? AND contract_id <=> ? AND installation_id=? AND processor_account_id=? AND livemode='.pa_autopay_livemode_flag().' AND status="pending"')->execute([$client['id'],$scope,$contractId,$installation,$account]);
        $pdo->prepare('INSERT INTO autopay_enrollments(client_id,contract_id,scope,processor_account_id,installation_id,livemode,stripe_customer_id,method_type,consent_version,consent_text,verified_email,consent_at,consent_proof) VALUES (?,?,?,?,?,?,?,?,?,?,?,NOW(),?)')->execute([$client['id'],$contractId,$scope,$account,$installation,(int)pa_autopay_livemode(),'',$method,PA_AUTOPAY_CONSENT_VERSION,$consent,$client['email'],hash('sha256',json_encode($session['autopay_verified']))]);
        $id=(int)$pdo->lastInsertId();$pdo->commit();
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    // The audit row keeps the IP address and browser that gave consent.
    audit_log($pdo,'autopay.consent','client',(int)$client['id'],['authorization_id'=>$id,'scope'=>$scope,'method_type'=>$method,'consent_version'=>PA_AUTOPAY_CONSENT_VERSION,'livemode'=>pa_autopay_livemode()]);
    try {
        $customer=$transport('POST','customers',['name'=>$client['name'],'email'=>$client['email'],'metadata'=>['pa_client_id'=>(string)$client['id'],'pa_autopay_installation_id'=>$installation]],'autopay-customer-'.bin2hex(random_bytes(16)));
        if(empty($customer['id']) || (bool)($customer['livemode']??false)!==pa_autopay_livemode())throw new DomainException('Stripe customer could not be verified.');
        pa_autopay_bind_pending_setup($pdo,$client,$id,$installation,$account,'stripe_customer_id',(string)$customer['id']);
        $metadata=['pa_autopay_authorization_id'=>(string)$id,'pa_client_id'=>(string)$client['id'],'pa_autopay_installation_id'=>$installation,'pa_autopay_account_id'=>$account];
        // Authorization row IDs can repeat across installations or restored snapshots.
        $setupKey = 'autopay-setup-' . hash('sha256', $installation . ':' . $account . ':' . $id . ':' . $customer['id']);
        $checkout=$transport('POST','checkout/sessions',['mode'=>'setup','currency'=>'usd','customer'=>$customer['id'],'payment_method_types'=>[$method],'success_url'=>$return.'&setup_return=1','cancel_url'=>$return,'metadata'=>$metadata,'setup_intent_data'=>['metadata'=>$metadata]],$setupKey);
        if(empty($checkout['id']) || (bool)($checkout['livemode']??false)!==pa_autopay_livemode() || !preg_match('#^https://checkout\.stripe\.com/#',(string)($checkout['url']??'')))throw new DomainException('Stripe setup could not be verified.');
        pa_autopay_bind_pending_setup($pdo,$client,$id,$installation,$account,'checkout_session_id',(string)$checkout['id']);
        return $checkout;
    }catch(Throwable $e){
        // A failed or revoked setup must not remain eligible for a late webhook.
        // Keep older active consent and existing processing payments untouched.
        try{$pdo->prepare('UPDATE autopay_enrollments SET status="revoked",revoked_at=NOW() WHERE id=? AND client_id=? AND installation_id=? AND processor_account_id=? AND livemode='.pa_autopay_livemode_flag().' AND status="pending"')->execute([$id,$client['id'],$installation,$account]);}catch(Throwable $cleanupError){error_log('[autopay] Pending setup requires review.');}
        throw $e;
    }
}

/** Recheck the reserved consent after each network call, without holding locks across I/O. */
function pa_autopay_bind_pending_setup(PDO $pdo,array $client,int $id,string $installation,string $account,string $column,string $value): void {
    if(!in_array($column,['stripe_customer_id','checkout_session_id'],true))throw new LogicException('Invalid setup binding.');
    $pdo->beginTransaction();
    try {
        $s=$pdo->prepare('SELECT email FROM clients WHERE id=? FOR UPDATE');$s->execute([$client['id']]);
        if($s->fetchColumn()!==$client['email'])throw new DomainException('The client email changed. Verify the current email again.');
        $s=$pdo->prepare('SELECT status FROM autopay_enrollments WHERE id=? AND client_id=? AND installation_id=? AND processor_account_id=? AND livemode='.pa_autopay_livemode_flag().' FOR UPDATE');
        $s->execute([$id,$client['id'],$installation,$account]);
        if($s->fetchColumn()!=='pending')throw new DomainException('AutoPay authorizations changed. Verify your email and start setup again.');
        $pdo->prepare("UPDATE autopay_enrollments SET {$column}=? WHERE id=? AND status=\"pending\"")->execute([$value,$id]);
        $pdo->commit();
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}

/** Called only after signature validation; independently retrieve Stripe objects. */
function pa_autopay_setup_event(PDO $pdo,array $event,array $config,callable $transport): bool {
    if(!pa_autopay_enabled($config) || ($event['type']??'')!=='setup_intent.succeeded' || !array_key_exists('livemode',$event) || $event['livemode']!==pa_autopay_livemode())return false;
    $object=$event['data']['object']??[];$id=(int)($object['metadata']['pa_autopay_authorization_id']??0);if(!$id)return false;
    $intent=$transport('GET','setup_intents/'.rawurlencode((string)$object['id']),[],null);
    $method=$transport('GET','payment_methods/'.rawurlencode((string)($intent['payment_method']??'')),[],null);
    $pdo->beginTransaction();
    try {
        $s=$pdo->prepare('SELECT client_id FROM autopay_enrollments WHERE id=?');$s->execute([$id]);$clientId=(int)$s->fetchColumn();
        $s=$pdo->prepare('SELECT email FROM clients WHERE id=? FOR UPDATE');$s->execute([$clientId]);$currentEmail=$s->fetchColumn();
        $s=$pdo->prepare('SELECT * FROM autopay_enrollments WHERE id=? FOR UPDATE');$s->execute([$id]);$auth=$s->fetch(PDO::FETCH_ASSOC);
        if(!$auth || $auth['status']!=='pending'){$pdo->rollBack();return false;}
        if($currentEmail!==$auth['verified_email'] || ($intent['id']??'')!==($object['id']??'') || ($method['id']??'')!==($intent['payment_method']??'') || ($auth['method_type']==='us_bank_account'&&empty($intent['mandate'])))throw new DomainException('AutoPay setup verification mismatch.');
        $m=$intent['metadata']??[];
        if(($intent['status']??'')!=='succeeded' || ($intent['usage']??'')!=='off_session' || ($intent['livemode']??null)!==pa_autopay_livemode() || ($method['livemode']??null)!==pa_autopay_livemode() || ($intent['customer']??'')!==$auth['stripe_customer_id'] || ($method['customer']??'')!==$auth['stripe_customer_id'] || ($method['type']??'')!==$auth['method_type'] || (string)($m['pa_autopay_authorization_id']??'')!==(string)$id || (string)($m['pa_client_id']??'')!==(string)$auth['client_id'] || ($m['pa_autopay_installation_id']??'')!==$auth['installation_id'] || ($m['pa_autopay_account_id']??'')!==$auth['processor_account_id'] || $auth['installation_id']!==(string)getenv('AUTOPAY_INSTALLATION_ID') || $auth['processor_account_id']!==(string)getenv('AUTOPAY_STRIPE_ACCOUNT_ID'))throw new DomainException('AutoPay setup binding mismatch.');
        $pdo->prepare('UPDATE autopay_enrollments SET status="revoked",revoked_at=NOW() WHERE client_id=? AND scope=? AND contract_id <=> ? AND installation_id=? AND processor_account_id=? AND livemode='.pa_autopay_livemode_flag().' AND id<>? AND status IN ("active","pending")')->execute([$auth['client_id'],$auth['scope'],$auth['contract_id'],$auth['installation_id'],$auth['processor_account_id'],$id]);
        $last4=(string)($method[$method['type']]['last4']??'');if(!preg_match('/^[0-9]{4}$/D',$last4))$last4=null;
        $pdo->prepare('UPDATE autopay_enrollments SET status="active",payment_method_id=?,setup_intent_id=?,last4=?,verified_at=NOW(),effective_from=NOW(),management_token=COALESCE(management_token,?) WHERE id=?')->execute([$method['id'],$intent['id'],$last4,bin2hex(random_bytes(32)),$id]);
        $pdo->prepare('INSERT IGNORE INTO autopay_enrollment_notifications(enrollment_id) VALUES (?)')->execute([$id]);
        $pdo->commit();
        audit_log($pdo,'autopay.activated','client',(int)$auth['client_id'],['authorization_id'=>$id,'method_type'=>$auth['method_type']]);
        return true;
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}

function pa_autopay_revoke(PDO $pdo,array $client,array $session,int $id): bool {
    if(!pa_autopay_authority($client,$session))throw new DomainException('Verify your email before managing AutoPay.');
    if(!pa_autopay_revoke_authorization($pdo,$client,$id))return false;
    audit_log($pdo,'autopay.revoked_by_client','client',(int)$client['id'],['authorization_id'=>$id===0?'all':$id]);
    return true;
}

/** Caller must establish verified client or staff authority. Zero disables all scopes. */
function pa_autopay_revoke_authorization(PDO $pdo,array $client,int $id): bool {
    $installation=(string)getenv('AUTOPAY_INSTALLATION_ID');
    $account=(string)getenv('AUTOPAY_STRIPE_ACCOUNT_ID');
    if($id<0 || !preg_match('/^[a-zA-Z0-9_-]{8,64}$/D',$installation)
        || !preg_match('/^acct_[a-zA-Z0-9]+$/D',$account))throw new DomainException('AutoPay management is unavailable.');
    $pdo->beginTransaction();
    try {
        $s=$pdo->prepare('SELECT email FROM clients WHERE id=? FOR UPDATE');$s->execute([$client['id']]);if($s->fetchColumn()!==$client['email'])throw new DomainException('Verify the current client email again.');
        if($id===0) {
            $s=$pdo->prepare('UPDATE autopay_enrollments SET status="revoked",revoked_at=NOW() WHERE client_id=? AND installation_id=? AND processor_account_id=? AND livemode='.pa_autopay_livemode_flag().' AND status IN ("pending","active")');
            $s->execute([$client['id'],$installation,$account]);
        } else {
            $s=$pdo->prepare('SELECT * FROM autopay_enrollments WHERE id=? AND client_id=? AND installation_id=? AND processor_account_id=? AND livemode='.pa_autopay_livemode_flag().' FOR UPDATE');
            $s->execute([$id,$client['id'],$installation,$account]);$auth=$s->fetch(PDO::FETCH_ASSOC);
            if(!$auth)throw new DomainException('This AutoPay authorization is unavailable.');
            $s=$pdo->prepare('UPDATE autopay_enrollments SET status="revoked",revoked_at=NOW() WHERE client_id=? AND scope=? AND contract_id <=> ? AND installation_id=? AND processor_account_id=? AND livemode='.pa_autopay_livemode_flag().' AND status IN ("pending","active")');
            $s->execute([$client['id'],$auth['scope'],$auth['contract_id'],$installation,$account]);
        }
        $changed=$s->rowCount()>0;
        $pdo->commit();return $changed;
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}
