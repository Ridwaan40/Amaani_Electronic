<?php

$password = 'xasan454';

$dbHash = '$2y$10$RQz8Y2bJxct7BOfzFL/u1eEEzyMveUAqidxCRdy66NKY5nIoKh89O';

if (password_verify($password, $dbHash)) {
    echo 'Database password is correct';
} else {
    echo 'Database password does not match';
}