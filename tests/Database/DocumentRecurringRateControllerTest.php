<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/migrations/migration_lib.php';
require_once dirname(__DIR__, 2) . '/src/utils/recurring_billing.php';

/** Actual controller execution with synthetic authenticated sessions and real MySQL. */
final class DocumentRecurringRateControllerTest extends TestCase
{
    private PDO $pdo;
    private int $client = 0;
    private array $users = [];

    protected function setUp(): void
    {
        try {
            $this->pdo = migration_connection();
            $this->pdo->query('SELECT monthly_rate FROM contracts LIMIT 0');
        } catch (Throwable) {
            self::markTestSkipped('Migrated MySQL is required for controller integration tests.');
        }
        foreach (['admin','user'] as $role) {
            $this->pdo->prepare('INSERT INTO users (username,email,password_hash,role,is_disabled) VALUES (?,?,?,?,1)')
                ->execute(['Synthetic rate controller ' . bin2hex(random_bytes(4)),bin2hex(random_bytes(8)).'@example.invalid',password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT),$role]);
            $this->users[] = (int)$this->pdo->lastInsertId();
        }
        $this->pdo->exec("INSERT INTO clients (name,email) VALUES ('Synthetic rate controller client','never-send@example.invalid')");
        $this->client = (int)$this->pdo->lastInsertId();
    }

    protected function tearDown(): void
    {
        if (!isset($this->pdo)) return;
        if ($this->pdo->inTransaction()) $this->pdo->rollBack();
        if ($this->client) {
            foreach (['invoice'=>'invoices','contract'=>'contracts','quote'=>'quotes'] as $type=>$table) {
                foreach ($this->rows($table) as $row) {
                    $this->pdo->prepare('DELETE FROM document_revisions WHERE document_type=? AND document_id=?')->execute([$type,$row['id']]);
                    $this->pdo->prepare('DELETE FROM public_links WHERE document_type=? AND document_id=?')->execute([$type,$row['id']]);
                }
                $this->pdo->prepare("DELETE FROM $table WHERE client_id=?")->execute([$this->client]);
            }
            $this->pdo->prepare('DELETE FROM jobs WHERE client_id=?')->execute([$this->client]);
            $this->pdo->prepare('DELETE FROM activity_log WHERE client_id=?')->execute([$this->client]);
            $this->pdo->prepare('DELETE FROM clients WHERE id=?')->execute([$this->client]);
        }
        foreach ($this->users as $id) $this->pdo->prepare('DELETE FROM users WHERE id=?')->execute([$id]);
    }

    private function rows(string $table): array
    {
        $statement = $this->pdo->prepare("SELECT * FROM $table WHERE client_id=? ORDER BY id");
        $statement->execute([$this->client]);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    private function basePost(): array
    {
        return ['client_id'=>$this->client,'doc_type'=>'long_term','scope'=>'Signed service terms remain separate',
            'rate_basis'=>'monthly','monthly_rate'=>'100.01','price_per_invoice'=>'1','lt_price_per_invoice'=>'1',
            'start_date'=>'2026-01-01','lt_start_date'=>'2026-01-01','billing_interval_count'=>1,'lt_billing_interval_count'=>1,
            'billing_interval_unit'=>'year','lt_billing_interval_unit'=>'year','pricing_type'=>'per_invoice','lt_pricing_type'=>'per_invoice',
            'billing_start_mode'=>'manual','deposit_type'=>'none','deposit_value'=>'0','discount_type'=>'none','tax_percent'=>'0','document_issuer_mode'=>'company'];
    }

    private function post(string $controller, array $post, bool $publicCsrf = false, bool $unauthorized = false, array $config = []): array
    {
        $root = dirname(__DIR__, 2);
        $log = tempnam(sys_get_temp_dir(), 'pa-rate-controller-');
        $response = tempnam(sys_get_temp_dir(), 'pa-rate-response-');
        self::assertNotFalse($log);self::assertNotFalse($response);
        $user = $unauthorized ? $this->users[1] : $this->users[0];
        $script = 'require '.var_export($root.'/vendor/autoload.php',true).';'
            .'ini_set("log_errors","1");ini_set("error_log",'.var_export($log,true).');'
            .'session_start();$_SESSION=["user"=>["id"=>'.$user.',"role"=>'.var_export($unauthorized?'user':'admin',true).']];'
            .'$_POST='.var_export($post,true).';$_SERVER["REQUEST_METHOD"]="POST";$_SERVER["REMOTE_ADDR"]="192.0.2.90";$_SERVER["HTTP_X_REQUESTED_WITH"]="XMLHttpRequest";'
            .'require '.var_export($root.'/src/config/db.php',true).';require '.var_export($root.'/src/config/app.php',true).';require '.var_export($root.'/src/utils/acl.php',true).';'
            .'$appConfig='.var_export($config,true).'+$appConfig;$appConfig["invoice_auto_email_on_generate"]=0;$appConfig["quote_auto_create_contract"]=1;$appConfig["smtp_host"]="";$appConfig["email_provider"]="disabled";'
            .'register_shutdown_function(static function(){file_put_contents('.var_export($response,true).',json_encode(["status"=>http_response_code()]));});';
        if ($publicCsrf) $script .= 'require '.var_export($root.'/src/utils/csrf_sf.php',true).';$_POST["csrf"]=csrf_sf_token("public_quote_action");';
        $script .= 'require '.var_export($root.'/src/controllers/'.$controller,true).';';
        try {
            chmod($log, 0600);chmod($response, 0600);
            $process = proc_open([PHP_BINARY,'-r',$script],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,$root);
            self::assertIsResource($process);fclose($pipes[0]);
            $stdout = stream_get_contents($pipes[1]);$stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);fclose($pipes[2]);$exit = proc_close($process);
            $result = ['exit'=>$exit,'stdout'=>$stdout,'stderr'=>$stderr,'log'=>file_get_contents($log),'response'=>json_decode((string)file_get_contents($response),true)];
            self::assertSame(0, $exit, $stderr . $result['log']);
            return $result;
        } finally {
            unlink($log);unlink($response);
        }
    }

    private function service(int $contractId): array
    {
        $statement = $this->pdo->prepare('SELECT * FROM contract_recurring_services WHERE contract_id=? AND is_base=1');
        $statement->execute([$contractId]);
        return $statement->fetch(PDO::FETCH_ASSOC);
    }

    public function testContractCreationRecalculatesForgedAnnualAmountAndDraftEditsPreserveBasis(): void
    {
        $result = $this->post('contract/long_term_contracts_create.php', $this->basePost());
        $rows = $this->rows('contracts');self::assertCount(1, $rows, $result['log']);$contract = $rows[0];
        self::assertSame('1200.12', $contract['price_per_invoice']);
        self::assertSame('1200.12', $contract['total']);
        self::assertSame('monthly', $contract['rate_basis']);
        self::assertSame('100.01', $this->service((int)$contract['id'])['monthly_rate']);

        $edit = array_replace($this->basePost(), ['id'=>$contract['id'],'billing_interval_unit'=>'month','monthly_rate'=>'125.03','next_invoice_date'=>'2026-01-01']);
        $result = $this->post('contract/contracts_update.php', $edit);
        $edited = $this->rows('contracts')[0];
        self::assertSame('125.03', $edited['price_per_invoice'], $result['log']);
        self::assertSame('125.03', $this->service((int)$contract['id'])['amount']);
        unset($edit['rate_basis'],$edit['monthly_rate']);$edit['price_per_invoice']='0.01';
        $this->post('contract/contracts_update.php', $edit);
        self::assertSame('125.03', $this->rows('contracts')[0]['price_per_invoice']);
        self::assertSame('monthly', $this->rows('contracts')[0]['rate_basis']);
        $beforeInvalid = $this->rows('contracts')[0];
        $beforeService = $this->service((int)$contract['id']);
        $this->post('contract/contracts_update.php', array_replace($edit,['billing_interval_unit'=>'week']));
        self::assertSame($beforeInvalid,$this->rows('contracts')[0]);
        self::assertSame($beforeService,$this->service((int)$contract['id']));
        $this->post('contract/contracts_update.php', array_replace($edit,['rate_basis'=>'per_period','price_per_invoice'=>'450.67']));
        self::assertSame('per_period',$this->rows('contracts')[0]['rate_basis']);
        self::assertSame('450.67',$this->rows('contracts')[0]['price_per_invoice']);
        self::assertNull($this->rows('contracts')[0]['monthly_rate']);
        self::assertNull($this->service((int)$contract['id'])['monthly_rate']);
    }

    public function testSkippedFormRowsDoNotMoveSubItemsToTheWrongParent(): void
    {
        // Row 1 is blank and row 4 is a sub-item of that blank row: both are skipped or lifted, never re-parented.
        $post = ['client_id'=>$this->client,'doc_type'=>'regular','billing_mode'=>'standard','discount_type'=>'none','discount_value'=>'0','tax_percent'=>'0','deposit_type'=>'none','deposit_value'=>'0','document_issuer_mode'=>'company',
            'item'=>['2D Map','','Additional acres','Standard Photo package','Orphan export','Extra export'],
            'item_desc'=>['','','','','',''],'item_qty'=>['1','1','30','1','1','1'],'item_price'=>['300','0','10','150','5','25'],
            'item_billing_unit'=>array_fill(0,6,'each'),'item_library_id'=>array_fill(0,6,''),
            'item_key'=>['a','b','c','d','e','f'],'item_parent_key'=>['','','a','','b','d']];
        $result = $this->post('quote/quotes_create.php', $post);
        $quote = $this->rows('quotes');self::assertCount(1,$quote,$result['log']);
        $stmt = $this->pdo->prepare('SELECT i.item, p.item AS parent FROM quote_items i LEFT JOIN quote_items p ON p.id=i.parent_item_id WHERE i.quote_id=? ORDER BY i.id');
        $stmt->execute([$quote[0]['id']]);
        self::assertSame([
            ['item'=>'2D Map','parent'=>null],
            ['item'=>'Additional acres','parent'=>'2D Map'],
            ['item'=>'Standard Photo package','parent'=>null],
            ['item'=>'Orphan export','parent'=>null],
            ['item'=>'Extra export','parent'=>'Standard Photo package'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
        foreach ($this->rows('quotes') as $row) $this->pdo->prepare('DELETE FROM quote_items WHERE quote_id=?')->execute([$row['id']]);
    }

    public function testLegacyContractWithoutRateFieldsKeepsPerInvoiceAmount(): void
    {
        $post = $this->basePost();unset($post['rate_basis'],$post['monthly_rate']);$post['price_per_invoice']='650.23';
        $result = $this->post('contract/long_term_contracts_create.php', $post);
        $rows = $this->rows('contracts');self::assertCount(1,$rows,$result['log']);
        self::assertSame('per_period',$rows[0]['rate_basis']);self::assertNull($rows[0]['monthly_rate']);
        self::assertSame('650.23',$rows[0]['price_per_invoice']);
        self::assertSame('650.23',$this->service((int)$rows[0]['id'])['amount']);
    }

    public function testQuoteCreationEditAndAuthenticatedConversionCarryMonthlyRate(): void
    {
        $result = $this->post('quote/quotes_create.php',$this->basePost());
        $quotes = $this->rows('quotes');self::assertCount(1,$quotes,$result['log']);$quote = $quotes[0];
        self::assertSame('1200.12',$quote['price_per_invoice']);self::assertSame('monthly',$quote['rate_basis']);
        $result = $this->post('quote/quotes_update.php',array_replace($this->basePost(),['id'=>$quote['id'],'monthly_rate'=>'125.03']));
        $quote = $this->rows('quotes')[0];self::assertSame('1500.36',$quote['price_per_invoice'],$result['log']);
        $this->post('quote/quotes_update.php',array_replace($this->basePost(),['id'=>$quote['id'],'billing_interval_unit'=>'week']));
        self::assertSame($quote,$this->rows('quotes')[0], 'Invalid cadence must not partially mutate a draft quote.');
        $this->pdo->prepare('UPDATE quotes SET status="pending" WHERE id=?')->execute([$quote['id']]);
        $result = $this->post('quote/quote_approve.php',['id'=>$quote['id']]);
        $contracts = $this->rows('contracts');self::assertCount(1,$contracts,$result['log']);
        self::assertSame('monthly',$contracts[0]['rate_basis']);self::assertSame('125.03',$contracts[0]['monthly_rate']);
        self::assertSame('1500.36',$contracts[0]['price_per_invoice']);
        self::assertSame('125.03',$this->service((int)$contracts[0]['id'])['monthly_rate']);
        self::assertCount(0,$this->rows('invoices'),'Quote acceptance must not bill an unsigned recurring agreement.');
    }

    public function testPublicQuoteApprovalCarriesRateThroughRealTokenAndCsrfValidation(): void
    {
        $result = $this->post('quote/quotes_create.php',$this->basePost());
        $quotes = $this->rows('quotes');self::assertCount(1,$quotes,$result['log']);$quote = $quotes[0];
        $this->pdo->prepare('UPDATE quotes SET status="pending" WHERE id=?')->execute([$quote['id']]);
        $token = bin2hex(random_bytes(24));
        $this->pdo->prepare('INSERT INTO public_links (token,document_type,document_id,expires_at,revoked) VALUES (?,"quote",?,DATE_ADD(NOW(),INTERVAL 1 DAY),0)')->execute([$token,$quote['id']]);
        $result = $this->post('public_view/public_quote_action.php',['token'=>$token,'action'=>'approve'],true);
        $contracts = $this->rows('contracts');self::assertCount(1,$contracts,$result['log'] . $result['stdout']);
        self::assertSame('monthly',$contracts[0]['rate_basis']);self::assertSame('100.01',$contracts[0]['monthly_rate']);
        self::assertSame('1200.12',$this->service((int)$contracts[0]['id'])['amount']);
        self::assertCount(0,$this->rows('invoices'));
    }

    public function testInvalidWeeklyMonthlyRateCreatesNoDocuments(): void
    {
        $post = array_replace($this->basePost(),['billing_interval_unit'=>'week','lt_billing_interval_unit'=>'week']);
        $this->post('contract/long_term_contracts_create.php',$post);
        $this->post('quote/quotes_create.php',$post);
        self::assertCount(0,$this->rows('contracts'));self::assertCount(0,$this->rows('quotes'));self::assertCount(0,$this->rows('invoices'));
    }

    public function testFixedEndRejectsPartialAnnualQuoteAndContractButAcceptsFullYear(): void
    {
        $post=array_replace($this->basePost(),['end_date_type'=>'fixed','lt_end_date_type'=>'fixed','end_date'=>'2026-06-30','lt_end_date'=>'2026-06-30']);
        $this->post('contract/long_term_contracts_create.php',$post);
        $this->post('quote/quotes_create.php',$post);
        self::assertCount(0,$this->rows('contracts'));self::assertCount(0,$this->rows('quotes'));
        $post['end_date']='2026-12-31';$post['lt_end_date']='2026-12-31';
        $contractResult=$this->post('contract/long_term_contracts_create.php',$post);
        $quoteResult=$this->post('quote/quotes_create.php',$post);
        self::assertCount(1,$this->rows('contracts'),$contractResult['log']);self::assertCount(1,$this->rows('quotes'),$quoteResult['log']);
    }

    public function testDraftQuoteRejectsAnnualFrequencyPastItsExistingFixedEnd(): void
    {
        $post=array_replace($this->basePost(),['billing_interval_unit'=>'month','lt_billing_interval_unit'=>'month','end_date_type'=>'fixed','lt_end_date_type'=>'fixed','end_date'=>'2026-06-30','lt_end_date'=>'2026-06-30']);
        $result=$this->post('quote/quotes_create.php',$post);
        $rows=$this->rows('quotes');self::assertCount(1,$rows,$result['log']);$before=$rows[0];
        $this->post('quote/quotes_update.php',array_replace($this->basePost(),['id'=>$before['id']]));
        self::assertSame($before,$this->rows('quotes')[0],'Rejected annual cadence must preserve original dates, price and rate.');
    }

    public function testOngoingContractIgnoresStaleHiddenEndDateOnCreateAndEdit(): void
    {
        $post=array_replace($this->basePost(),['end_date_type'=>'ongoing','end_date'=>'2026-06-30']);
        $result=$this->post('contract/long_term_contracts_create.php',$post);
        $rows=$this->rows('contracts');self::assertCount(1,$rows,$result['log']);
        self::assertNull($rows[0]['end_date']);
        $post['id']=$rows[0]['id'];$post['monthly_rate']='125.03';$post['next_invoice_date']='2026-01-01';
        $result=$this->post('contract/contracts_update.php',$post);
        self::assertSame('1500.36',$this->rows('contracts')[0]['price_per_invoice'],$result['log']);self::assertNull($this->rows('contracts')[0]['end_date']);
    }

    public function testNewAnnualServiceUsesFirstInvoiceAnniversaryAndRejectsPartialYear(): void
    {
        $result = $this->post('contract/long_term_contracts_create.php',$this->basePost());
        $contracts = $this->rows('contracts');self::assertCount(1,$contracts,$result['log']);$id = (int)$contracts[0]['id'];
        $year = (int)date('Y') + 1;
        $first = $year . '-02-01';
        $this->pdo->prepare('UPDATE contracts SET status="active",signed_pdf_path="synthetic.pdf" WHERE id=?')->execute([$id]);
        $post = ['contract_id'=>$id,'service_id'=>0,'name'=>'Delayed annual service','amount'=>'1','rate_basis'=>'monthly','monthly_rate'=>'100.01','billing_interval_count'=>1,'billing_interval_unit'=>'year','effective_from'=>$year.'-01-01','next_invoice_date'=>$first,'client_approved'=>1,'effective_until'=>$year.'-06-30'];
        $this->post('contract/long_term_recurring_service_save.php',$post);
        $stmt=$this->pdo->prepare('SELECT * FROM contract_recurring_services WHERE contract_id=? AND is_base=0');$stmt->execute([$id]);
        self::assertSame([], $stmt->fetchAll(PDO::FETCH_ASSOC),'Short service end must reject the new annual schedule.');
        unset($post['effective_until']);
        $result=$this->post('contract/long_term_recurring_service_save.php',$post);
        $stmt->execute([$id]);$services=$stmt->fetchAll(PDO::FETCH_ASSOC);self::assertCount(1,$services,$result['log']);
        self::assertSame($first,$services[0]['billing_anchor_date']);
        $invoice=generate_recurring_invoice($this->pdo,['id'=>$id],['invoice_auto_email_on_generate'=>0,'brand_name'=>'Synthetic tests','from_company'=>'Synthetic tests'],new DateTimeImmutable($first));
        self::assertNotNull($invoice);
        $coverage=$this->pdo->prepare('SELECT * FROM recurring_invoice_coverage WHERE invoice_id=?');$coverage->execute([$invoice]);$period=$coverage->fetch(PDO::FETCH_ASSOC);
        self::assertSame($first,$period['coverage_start']);
        self::assertSame(($year+1).'-02-01',$period['coverage_end'],'Annual monthly-rate invoice must cover twelve months from its first billing date.');
        self::assertSame('1200.12',$period['amount']);
    }

    public function testServiceSaveRejectsStaleBoundaryAndUnauthorizedUserBeforeQueuingApprovedChange(): void
    {
        $result = $this->post('contract/long_term_contracts_create.php',$this->basePost());
        $contracts = $this->rows('contracts');self::assertCount(1,$contracts,$result['log']);$id = (int)$contracts[0]['id'];
        $renewal = date('Y-m-d',strtotime('+1 year'));
        $this->pdo->prepare('UPDATE contracts SET status="active",signed_pdf_path="synthetic.pdf",next_invoice_date=? WHERE id=?')->execute([$renewal,$id]);
        $this->pdo->prepare('UPDATE contract_recurring_services SET status="active",next_invoice_date=? WHERE contract_id=?')->execute([$renewal,$id]);
        $before = $this->service($id);
        $post = ['contract_id'=>$id,'service_id'=>$before['id'],'name'=>$before['name'],'amount'=>'1','rate_basis'=>'monthly','monthly_rate'=>'100.01','billing_interval_count'=>1,'billing_interval_unit'=>'month','effective_from'=>date('Y-m-d'),'next_invoice_date'=>date('Y-m-d'),'client_approved'=>1];
        $this->post('contract/long_term_recurring_service_save.php',$post);
        $count = $this->pdo->prepare('SELECT COUNT(*) FROM contract_recurring_service_changes WHERE contract_id=?');$count->execute([$id]);self::assertSame(0,(int)$count->fetchColumn());
        self::assertSame($before,$this->service($id));
        $post['next_invoice_date']=$renewal;$post['effective_from']=$renewal;
        $denied=$this->post('contract/long_term_recurring_service_save.php',$post,false,true);
        self::assertSame(403,$denied['response']['status']);$count->execute([$id]);self::assertSame(0,(int)$count->fetchColumn());
        $this->post('contract/long_term_recurring_service_save.php',$post);
        $count->execute([$id]);self::assertSame(1,(int)$count->fetchColumn());self::assertSame($before,$this->service($id));
        $stmt=$this->pdo->prepare('SELECT * FROM contract_recurring_service_changes WHERE contract_id=?');$stmt->execute([$id]);$change=$stmt->fetch(PDO::FETCH_ASSOC);
        self::assertSame($renewal,$change['effective_date']);self::assertSame('approved',$change['state']);
        self::assertSame('100.01',json_decode($change['new_values'],true)['amount']);
    }

    /** An active $75/month service whose current period [start, renewal) is billed. @return array{0:int,1:array} */
    private function billedService(string $start, string $renewal): array
    {
        $this->post('contract/long_term_contracts_create.php',$this->basePost());
        $contracts = $this->rows('contracts');$id = (int)end($contracts)['id'];
        $this->pdo->prepare('UPDATE contracts SET status="active",signed_pdf_path="synthetic.pdf",next_invoice_date=?,billing_interval_unit="month" WHERE id=?')->execute([$renewal,$id]);
        $this->pdo->prepare('UPDATE contract_recurring_services SET status="active",approval_status="approved",rate_basis="per_period",monthly_rate=NULL,amount=75,billing_interval_unit="month",effective_from=?,billing_anchor_date=?,next_invoice_date=? WHERE contract_id=?')->execute([$start,$start,$renewal,$id]);
        $service = $this->service($id);
        $this->pdo->prepare('INSERT INTO invoices (contract_id,client_id,invoice_type,subtotal,total,balance_due,status) VALUES (?,?,"long_term",75,75,75,"unpaid")')->execute([$id,$this->client]);
        $this->pdo->prepare('INSERT INTO recurring_invoice_coverage (recurring_service_id,invoice_id,coverage_start,coverage_end,rate_basis,amount,schedule_snapshot) VALUES (?,?,?,?,"per_period",75,"{}")')->execute([$service['id'],(int)$this->pdo->lastInsertId(),$start,$renewal]);
        return [$id,$service];
    }

    private function upgrade(int $id, array $service, string $amount, array $extra = [], array $config = []): array
    {
        $post = $extra + ['contract_id'=>$id,'service_id'=>$service['id'],'name'=>$service['name'],'amount'=>$amount,'rate_basis'=>'per_period','billing_interval_count'=>1,'billing_interval_unit'=>'month','effective_from'=>$service['next_invoice_date'],'next_invoice_date'=>$service['next_invoice_date']];
        return $this->post('contract/long_term_recurring_service_save.php',$post,false,false,$config);
    }

    private function act(int $id, array $service, string $action, ?int $changeId = null, array $extra = [], array $config = []): array
    {
        return $this->post('contract/long_term_recurring_service_action.php',$extra + ['contract_id'=>$id,'service_id'=>$service['id'],'change_id'=>$changeId ?? $this->change($service)['id'],'service_action'=>$action],false,false,$config);
    }

    private function change(array $service): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM contract_recurring_service_changes WHERE recurring_service_id=? ORDER BY id DESC LIMIT 1');
        $stmt->execute([$service['id']]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    /** Live proration charges with their coverage. */
    private function prorations(array $service): array
    {
        $stmt = $this->pdo->prepare('SELECT i.id,i.subtotal,i.status,c.coverage_start,c.coverage_end FROM recurring_invoice_coverage c JOIN invoices i ON i.id=c.invoice_id WHERE c.recurring_service_id=? AND c.source="proration" ORDER BY c.id');
        $stmt->execute([$service['id']]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function expected(string $start, string $renewal, int $newMinor): string
    {
        return pa_recurring_rate_money(pa_recurring_proration_minor(7500,$newMinor,$start,$renewal,date('Y-m-d')));
    }

    public function testApprovingAnUpgradeBillsTheRestOfThePeriodOnceAndRenewalBillsTheNewPrice(): void
    {
        $start = date('Y-m-d',strtotime('-10 days'));$renewal = date('Y-m-d',strtotime($start.' +1 month'));
        [$id,$service] = $this->billedService($start,$renewal);
        $result = $this->upgrade($id,$service,'350');
        $queued = $this->change($service);
        self::assertSame(['pending','upgrade'],[$queued['state'] ?? null,$queued['kind'] ?? null],$result['log']);
        self::assertSame([],$this->prorations($service),'nothing is billed before the client approves');

        $result = $this->act($id,$service,'approve_change');
        $charges = $this->prorations($service);
        self::assertCount(1,$charges,$result['log']);
        self::assertSame([$this->expected($start,$renewal,35000),date('Y-m-d'),$renewal],[$charges[0]['subtotal'],$charges[0]['coverage_start'],$charges[0]['coverage_end']]);
        self::assertSame((int)$charges[0]['id'],(int)$this->change($service)['proration_invoice_id']);
        self::assertSame('75.00',$this->service($id)['amount'],'the new rate starts at renewal');

        $renewalInvoice = generate_recurring_invoice($this->pdo,['id'=>$id],['invoice_auto_email_on_generate'=>0,'brand_name'=>'Synthetic tests','from_company'=>'Synthetic tests'],new DateTimeImmutable($renewal));
        self::assertNotNull($renewalInvoice);
        $periods = $this->pdo->prepare('SELECT amount FROM recurring_invoice_coverage WHERE recurring_service_id=? AND source="period" AND coverage_start=?');
        $periods->execute([$service['id'],$renewal]);
        self::assertSame(['350.00'],$periods->fetchAll(PDO::FETCH_COLUMN),'renewal bills the new price exactly once');
        self::assertCount(1,$this->prorations($service));
    }

    public function testCancellingOrEndingAnApprovedUpgradeTakesItsChargeBack(): void
    {
        $start = date('Y-m-d',strtotime('-10 days'));$renewal = date('Y-m-d',strtotime($start.' +1 month'));
        [$id,$service] = $this->billedService($start,$renewal);
        $this->upgrade($id,$service,'350',['client_approved'=>1]);
        $first = (int)$this->change($service)['proration_invoice_id'];
        self::assertGreaterThan(0,$first);
        $result = $this->act($id,$service,'cancel_change');
        $status = $this->pdo->prepare('SELECT status FROM invoices WHERE id=?');$status->execute([$first]);
        self::assertSame('void',$status->fetchColumn(),$result['log']);
        self::assertSame([],$this->prorations($service),'its coverage goes with it');

        // A paid charge becomes a client credit when the service ends before the change.
        $this->upgrade($id,$service,'400',['client_approved'=>1]);
        $second = (int)$this->change($service)['proration_invoice_id'];
        self::assertGreaterThan($first,$second);
        $this->pdo->prepare('UPDATE invoices SET status="paid",amount_paid=total,balance_due=0 WHERE id=?')->execute([$second]);
        $this->pdo->prepare('UPDATE users SET is_disabled=0 WHERE id=?')->execute([$this->users[0]]);
        try {
            $result = $this->act($id,$service,'end');
            $credit = $this->pdo->prepare('SELECT original_amount FROM client_credits WHERE source_invoice_id=?');$credit->execute([$second]);
            $total = $this->pdo->prepare('SELECT total FROM invoices WHERE id=?');$total->execute([$second]);
            self::assertSame($total->fetchColumn(),$credit->fetchColumn(),$result['log']);
            self::assertSame([],$this->prorations($service));
            self::assertSame('ended',$this->service($id)['status']);
        } finally {
            $this->pdo->prepare('DELETE e FROM client_credit_events e JOIN client_credits c ON c.id=e.client_credit_id WHERE c.client_id=?')->execute([$this->client]);
            $this->pdo->prepare('DELETE FROM client_credits WHERE client_id=?')->execute([$this->client]);
            $this->pdo->prepare('UPDATE users SET is_disabled=1 WHERE id=?')->execute([$this->users[0]]);
        }
    }

    public function testApprovingOnRenewalDayBillsNothingAndRaisesNoError(): void
    {
        $start = date('Y-m-d',strtotime('-1 month'));$renewal = date('Y-m-d');
        [$id,$service] = $this->billedService($start,$renewal);
        $this->upgrade($id,$service,'350');
        $result = $this->act($id,$service,'approve_change');
        self::assertSame('applied',$this->change($service)['state'],'approved, and the renewal due today applies it at once: '.$result['log']);
        self::assertSame([],$this->prorations($service));
    }

    public function testStaffOverridesAreKeptUntilApprovalAndZeroSkipsTheCharge(): void
    {
        $start = date('Y-m-d',strtotime('-10 days'));$renewal = date('Y-m-d',strtotime($start.' +1 month'));
        [$id,$service] = $this->billedService($start,$renewal);
        $this->upgrade($id,$service,'350',['proration_amount'=>'120']);
        self::assertSame('120.00',$this->change($service)['proration_override']);
        $this->act($id,$service,'approve_change');
        self::assertSame(['120.00'],array_column($this->prorations($service),'subtotal'));

        [$id,$service] = $this->billedService($start,$renewal);
        $this->upgrade($id,$service,'350',['proration_amount'=>'0']);
        $this->act($id,$service,'approve_change');
        self::assertSame('approved',$this->change($service)['state']);
        self::assertSame([],$this->prorations($service),'a stored 0 skips the charge');

        [$id,$service] = $this->billedService($start,$renewal);
        $this->upgrade($id,$service,'350',['proration_amount'=>'120']);
        $this->act($id,$service,'approve_change',null,['proration_amount'=>'40']);
        self::assertSame(['40.00'],array_column($this->prorations($service),'subtotal'),'the amount typed at approval wins');
    }

    public function testReapprovingAfterAVoidBillsAFreshChargeThatOwnsTheCoverage(): void
    {
        $start = date('Y-m-d',strtotime('-10 days'));$renewal = date('Y-m-d',strtotime($start.' +1 month'));
        [$id,$service] = $this->billedService($start,$renewal);
        $this->upgrade($id,$service,'350',['client_approved'=>1]);
        $first = (int)$this->change($service)['proration_invoice_id'];
        $this->act($id,$service,'approve_change');
        self::assertSame($first,(int)$this->change($service)['proration_invoice_id'],'approving again while the charge is live bills nothing new');
        $this->pdo->prepare('UPDATE invoices SET status="void",balance_due=0 WHERE id=?')->execute([$first]);
        $result = $this->act($id,$service,'approve_change');
        $charges = $this->prorations($service);
        self::assertCount(1,$charges,$result['log']);
        self::assertNotSame($first,(int)$charges[0]['id']);
        self::assertSame(['unpaid',$this->expected($start,$renewal,35000)],[$charges[0]['status'],$charges[0]['subtotal']]);
    }

    public function testManualPolicyBillsNothingUntilRenewal(): void
    {
        $start = date('Y-m-d',strtotime('-10 days'));$renewal = date('Y-m-d',strtotime($start.' +1 month'));
        [$id,$service] = $this->billedService($start,$renewal);
        $this->upgrade($id,$service,'350',[],['recurring_proration_policy'=>'manual']);
        $this->act($id,$service,'approve_change',null,[],['recurring_proration_policy'=>'manual']);
        self::assertSame('approved',$this->change($service)['state']);
        self::assertSame([],$this->prorations($service));
    }

    public function testAReplayedSaveChangesNothing(): void
    {
        $start = date('Y-m-d',strtotime('-10 days'));$renewal = date('Y-m-d',strtotime($start.' +1 month'));
        [$id,$service] = $this->billedService($start,$renewal);
        $this->upgrade($id,$service,'350',['client_approved'=>1,'generation_key'=>str_repeat('a',32)]);
        $result = $this->upgrade($id,$service,'350',['client_approved'=>1,'generation_key'=>str_repeat('a',32)]);
        $changes = $this->pdo->prepare('SELECT COUNT(*) FROM contract_recurring_service_changes WHERE recurring_service_id=?');$changes->execute([$service['id']]);
        self::assertSame(1,(int)$changes->fetchColumn(),$result['log']);
        self::assertCount(1,$this->prorations($service));
    }

    public function testResubmittingTheSameTermsWithApprovalTickedApprovesTheQueuedChange(): void
    {
        $start = date('Y-m-d',strtotime('-10 days'));$renewal = date('Y-m-d',strtotime($start.' +1 month'));
        [$id,$service] = $this->billedService($start,$renewal);
        $this->upgrade($id,$service,'350');
        self::assertSame('pending',$this->change($service)['state']);
        $result = $this->upgrade($id,$service,'350',['client_approved'=>1]);
        $changes = $this->pdo->prepare('SELECT state FROM contract_recurring_service_changes WHERE recurring_service_id=?');$changes->execute([$service['id']]);
        self::assertSame(['approved'],$changes->fetchAll(PDO::FETCH_COLUMN),$result['log']);
        self::assertSame([$this->expected($start,$renewal,35000)],array_column($this->prorations($service),'subtotal'));
    }
}
