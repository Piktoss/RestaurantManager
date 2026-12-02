<?php

declare(strict_types=1);

use App\Auth\Entity\User;
use App\Auth\DTO\AccountDetailsInput;
use App\Auth\DTO\InviteEmployeeInput;
use App\Auth\DTO\CreateManagerInput;
use App\Auth\Exception\IdentityConflict;
use App\Auth\Exception\InvalidInvitation;
use App\Auth\Service\AccountService;
use App\Auth\Service\InvitationService;
use App\Auth\Service\ManagerBootstrapService;
use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__, 3) . '/vendor/autoload.php';
(new Dotenv())->bootEnv(dirname(__DIR__, 3) . '/.env');
$input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$kernel = new App\Kernel('test', true);
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');
if (isset($input['time'])) {
    $container->set('clock', new Symfony\Component\Clock\MockClock($input['time']));
}
$db = $container->get('doctrine')->getConnection();
if (!preg_match('/^plan03_[a-z0-9_]+_test$/D', $db->fetchOne('SELECT current_database()'))) {
    throw new LogicException('Disposable identity database required.');
}
$db->executeQuery("SELECT set_config('application_name', ?, false)", [$input['name']])->free();
try {
    if ($input['operation'] === 'deactivate') {
        $actor = $container->get('doctrine')->getManager()->find(User::class, $input['actor']);
        $container->get(AccountService::class)->deactivate($actor, $input['target']);
    } elseif ($input['operation'] === 'invite') {
        $actor = $container->get('doctrine')->getManager()->find(User::class, $input['actor']);
        $container->get(InvitationService::class)->invite($actor, new InviteEmployeeInput($input['email'], 'ROLE_CHEF'));
    } elseif ($input['operation'] === 'accept') {
        $container->get(InvitationService::class)->accept($input['token'], new AccountDetailsInput('Salma', 'Test', 'LongStaffPassword123!', 'LongStaffPassword123!'));
    } elseif ($input['operation'] === 'bootstrap') {
        $container->get(ManagerBootstrapService::class)->create(new CreateManagerInput($input['email'], new AccountDetailsInput('Nadia', 'Test', 'LongManagerPassword123!', 'LongManagerPassword123!')));
    } else {
        throw new LogicException('Unknown test operation.');
    }
    echo 'OK';
} catch (IdentityConflict) {
    echo 'CONFLICT';
} catch (InvalidInvitation) {
    echo 'INVALID';
} finally {
    $kernel->shutdown();
}
