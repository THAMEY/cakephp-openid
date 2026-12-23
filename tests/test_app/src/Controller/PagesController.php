<?php
declare(strict_types=1);

namespace TestApp\Controller;

use Cake\Controller\Controller;
use Cake\Http\Response;

class PagesController extends Controller
{
    public function initialize(): void
    {
        parent::initialize();
        $this->loadComponent('Authentication.Authentication');
        $this->Authentication->allowUnauthenticated(['home']);
    }

    public function home(): Response
    {
        return $this->response->withStringBody('home');
    }

    public function secret(): Response
    {
        return $this->response->withStringBody('user ' . $this->Authentication->getIdentifier());
    }

    public function switchUser(string $id): Response
    {
        $this->Authentication->setIdentity($this->fetchTable('Users')->get($id));

        return $this->response->withStringBody('switched');
    }
}
