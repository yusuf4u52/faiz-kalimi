<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

include('connection.php');
require_once('helpers.php');
require_once('libraries/Google/autoload.php');

// Remember ?next= across the Google round-trip; honored after login below.
if (isset($_GET['next'])) {
    $_SESSION['post_login_redirect'] = sanitize_local_redirect((string) $_GET['next']);
}

/*******************************************
Make an API request on behalf of a user. In
this case we need to have a valid OAuth 2.0
token for the user, so we need to send them
through a login flow. To do this we need some
information from our API console project.
 *********************************************/
$client = new Google_Client();
$client->setClientId($client_id);
$client->setClientSecret($client_secret);
$client->setRedirectUri($redirect_uri);
$client->addScope("email");
$client->addScope("profile");

/************************************************
When we create the service here, we pass the
client to it. The client then queries the service
for the required scopes, and uses that when
generating the authentication URL later.
 **************************************************/
$service = new Google_Service_Oauth2($client);

/***********************************************
If we have a code back from the OAuth 2.0 flow,
we need to exchange that with the authenticate()
function. We store the resultant access token
bundle in the session, and redirect to ourself.
 ***********************************************/

if (isset($_GET['code'])) {
    $client->authenticate($_GET['code']);
    $_SESSION['access_token'] = $client->getAccessToken();
    header('Location: ' . filter_var($redirect_uri, FILTER_SANITIZE_URL));
    exit;
}

/************************************************
If we have an access token, we can make
requests, else we generate an authentication URL.
 *************************************************/
if (isset($_SESSION['access_token']) && $_SESSION['access_token']) {
    $client->setAccessToken($_SESSION['access_token']);
} else {
    $authUrl = $client->createAuthUrl();
}

if (isset($authUrl)) {
    header('Location: /fmb/index.php');
    exit;
} elseif (isset($_GET['status'])) {
    header('Location: /fmb/index.php?status=' . urlencode($_GET['status']));
    exit;
} else {
    $user = $service->userinfo->get();

    // Regenerate the session ID now that the user's privilege level has
    // changed (anonymous -> authenticated), so a session ID an attacker
    // may have fixed/observed before login can't be reused afterward.
    session_regenerate_id(true);

    $_SESSION['fromLogin'] = "true";
    $_SESSION['email'] = $user->email;

    $next = $_SESSION['post_login_redirect'] ?? null;
    unset($_SESSION['post_login_redirect']);
    header('Location: ' . ($next ?? 'index.php'));
    exit;
}
