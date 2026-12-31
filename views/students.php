<?php
$role = $user['role'];
$admin = $role === 'super_admin' || ($role === 'dojo_admin' && !empty($user['branch_id']));
$canManageStudent = $admin || ($role === 'instructor' && !empty($user['instructor_id']));
$error = null;
$action = null;
$documentCategories = [
    'membership_card' => 'Membership / karateka card',
    'certificate' => 'Certificate',
    'identity' => 'Identity document',
    'medical' => 'Medical document',
    'consent' => 'Consent form',
    'competition' => 'Competition document',
    'other' => 'Other',
];
$karatekaTextFields = [
    'current_belt_awarded_by' => ['Instructor who awarded current belt', 150, 'text'],
    'province' => ['Province', 100, 'text'],
    'district' => ['District', 100, 'text'],
    'sector' => ['Sector', 100, 'text'],
    'cell' => ['Cell', 100, 'text'],
    'village' => ['Village', 100, 'text'],
    'education_level' => ['Level of study', 100, 'text'],
    'occupation' => ['Occupation', 150, 'text'],
    'employer_name' => ['Employer name', 150, 'text'],
    'employer_address' => ['Employer address', 255, 'text'],
    'employer_phone' => ['Employer phone', 40, 'tel'],
    'emergency_contact_name' => ['Emergency contact name', 150, 'text'],
    'emergency_contact_relationship' => ['Relationship', 80, 'text'],
    'emergency_contact_phone' => ['Emergency contact phone', 40, 'tel'],
];
$branchQuery = "SELECT id,name FROM dojo_branches WHERE status='active'";
$branchParams = [];
if ($role === 'dojo_admin') {
    $branchQuery .= ' AND id=?';
    $branchParams[] = $user['branch_id'] ?? 0;
}
$branchQuery .= ' ORDER BY name';
$branches = [];
if ($admin) {
    $branchStatement = $pdo->prepare($branchQuery);
    $branchStatement->execute($branchParams);
    $branches = $branchStatement->fetchAll();
}
$editableBranches = [];
if ($canManageStudent) {
    $editableBranches = $pdo->query("SELECT id,name FROM dojo_branches WHERE status='active' ORDER BY name")->fetchAll();
}
$belts = $pdo->query('SELECT name FROM belt_ranks WHERE active=1 ORDER BY rank_order')->fetchAll(PDO::FETCH_COLUMN);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? 'create');
    $studentId = filter_input(INPUT_POST, 'student_id', FILTER_VALIDATE_INT);
    $studentFileActions = ['update_photo', 'delete_photo', 'upload_document', 'replace_document', 'delete_document'];
    if (in_array($action, $studentFileActions, true)) {
        if (!$canManageStudent && $role !== 'student_parent') {
            http_response_code(403);
            exit('You do not have permission to manage student files.');
        }
        if (!$studentId || !can_access_student($pdo, $user, (int)$studentId)) {
            http_response_code(404);
            exit('Student record not found.');
        }
        if (in_array($action, ['update_photo', 'delete_photo'], true)) {
            $oldPhotoQuery = $pdo->prepare('SELECT photo_path FROM students WHERE id=? AND deleted_at IS NULL');
            $oldPhotoQuery->execute([$studentId]);
            $oldPhoto = $oldPhotoQuery->fetchColumn();
            if ($action === 'delete_photo' && (!$oldPhoto || !is_string($oldPhoto))) {
                $error = 'This student does not have a photo to remove.';
            } else {
              try {
                $upload = $action === 'update_photo' ? store_student_upload($_FILES['photo'] ?? [], true) : null;
                $updateSql = 'UPDATE students SET photo_path=? WHERE id=? AND deleted_at IS NULL';
                $updateParams = [$upload['storage_key'] ?? null, $studentId];
                if ($role === 'dojo_admin') {
                    $updateSql .= ' AND branch_id=?';
                    $updateParams[] = $user['branch_id'];
                } elseif ($role === 'instructor') {
                    $updateSql .= ' AND EXISTS(SELECT 1 FROM class_students cs JOIN classes c ON c.id=cs.class_id WHERE cs.student_id=students.id AND c.instructor_id=?)';
                    $updateParams[] = $user['instructor_id'];
                }
                $update = $pdo->prepare($updateSql);
                $update->execute($updateParams);
                if ($update->rowCount() !== 1) {
                    if (is_array($upload)) {
                        remove_student_upload($upload['storage_key']);
                    }
                    $error = $action === 'delete_photo' ? 'The profile photo could not be removed.' : 'The profile photo could not be saved.';
                } else {
                    $cleanupFailed = false;
                    if (is_string($oldPhoto) && $oldPhoto !== '') {
                        try {
                            remove_student_upload($oldPhoto);
                        } catch (RuntimeException $cleanupException) {
                            $cleanupFailed = true;
                            error_log('Danketsu old student photo cleanup failed: ' . $cleanupException->getMessage());
                        }
                    }
                    $message = $action === 'delete_photo' ? 'Student photo removed.' : 'Student photo updated.';
                    if ($cleanupFailed) {
                        $message .= ' The previous file could not be removed.';
                    }
                    flash($message, $cleanupFailed ? 'error' : 'success');
                    header('Location: index.php?page=students&profile=' . (int)$studentId);
                    exit;
                }
              } catch (RuntimeException $exception) {
                $error = $exception->getMessage();
              } catch (PDOException $exception) {
                if (isset($upload['storage_key'])) {
                    try {
                        remove_student_upload($upload['storage_key']);
                    } catch (RuntimeException $cleanupException) {
                        error_log('Danketsu failed photo upload cleanup: ' . $cleanupException->getMessage());
                    }
                }
                error_log('Danketsu student photo update failed: ' . $exception->getMessage());
                $error = 'The student photo could not be saved.';
              }
            }
        } elseif ($action === 'upload_document') {
            $category = (string)($_POST['category'] ?? '');
            if (!isset($documentCategories[$category])) {
                $error = 'Choose a valid document category.';
            } else {
                try {
                    $upload = store_student_upload($_FILES['document'] ?? []);
                    try {
                        $insert = $pdo->prepare('INSERT INTO student_documents(student_id,uploaded_by,category,original_name,storage_key,mime_type,byte_size) VALUES(?,?,?,?,?,?,?)');
                        $insert->execute([$studentId, $user['id'], $category, $upload['original_name'], $upload['storage_key'], $upload['mime_type'], $upload['byte_size']]);
                    } catch (PDOException $exception) {
                        try {
                            remove_student_upload($upload['storage_key']);
                        } catch (RuntimeException $cleanupException) {
                            error_log('Danketsu failed document upload cleanup: ' . $cleanupException->getMessage());
                        }
                        throw $exception;
                    }
                    flash('Student document uploaded.');
                    header('Location: index.php?page=students&profile=' . (int)$studentId);
                    exit;
                } catch (RuntimeException $exception) {
                    $error = $exception->getMessage();
                } catch (PDOException $exception) {
                    error_log('Danketsu student document creation failed: ' . $exception->getMessage());
                    $error = 'The document could not be saved.';
                }
            }
        } else {
            $documentId = filter_input(INPUT_POST, 'document_id', FILTER_VALIDATE_INT);
            $documentQuery = $pdo->prepare('SELECT id,uploaded_by,storage_key FROM student_documents WHERE id=? AND student_id=?');
            $documentQuery->execute([$documentId, $studentId]);
            $document = $documentQuery->fetch();
            if (!$document || ($role === 'student_parent' && (int)$document['uploaded_by'] !== (int)$user['id'])) {
                http_response_code(404);
                exit('Document not found.');
            }
            if ($action === 'delete_document') {
                $delete = $pdo->prepare('DELETE FROM student_documents WHERE id=? AND student_id=?');
                $delete->execute([$documentId, $studentId]);
                if ($delete->rowCount() !== 1) {
                    $error = 'The document could not be deleted.';
                } else {
                    try {
                        remove_student_upload((string)$document['storage_key']);
                        flash('Student document deleted.');
                    } catch (RuntimeException $exception) {
                        error_log('Danketsu deleted document file cleanup failed: ' . $exception->getMessage());
                        flash('The document record was deleted, but its stored file could not be removed.', 'error');
                    }
                    header('Location: index.php?page=students&profile=' . (int)$studentId);
                    exit;
                }
            } else {
                $category = (string)($_POST['category'] ?? '');
                if (!isset($documentCategories[$category])) {
                    $error = 'Choose a valid document category.';
                } else {
                    try {
                        $upload = store_student_upload($_FILES['document'] ?? []);
                        try {
                            $replace = $pdo->prepare('UPDATE student_documents SET category=?,original_name=?,storage_key=?,mime_type=?,byte_size=? WHERE id=? AND student_id=?');
                            $replace->execute([$category, $upload['original_name'], $upload['storage_key'], $upload['mime_type'], $upload['byte_size'], $documentId, $studentId]);
                        } catch (PDOException $exception) {
                            try {
                                remove_student_upload($upload['storage_key']);
                            } catch (RuntimeException $cleanupException) {
                                error_log('Danketsu failed replacement cleanup: ' . $cleanupException->getMessage());
                            }
                            throw $exception;
                        }
                        try {
                            remove_student_upload((string)$document['storage_key']);
                            flash('Student document replaced.');
                        } catch (RuntimeException $exception) {
                            error_log('Danketsu replaced document cleanup failed: ' . $exception->getMessage());
                            flash('The document was replaced, but its previous file could not be removed.', 'error');
                        }
                        header('Location: index.php?page=students&profile=' . (int)$studentId);
                        exit;
                    } catch (RuntimeException $exception) {
                        $error = $exception->getMessage();
                    } catch (PDOException $exception) {
                        error_log('Danketsu student document replacement failed: ' . $exception->getMessage());
                        $error = 'The document could not be replaced.';
                    }
                }
            }
        }
    }
    if (!in_array($action, $studentFileActions, true)) {
        $studentActions = ['set_status', 'update', 'update_karateka_details', 'archive', 'restore'];
        if ($action === 'create' && !$admin) {
            http_response_code(403);
            exit('You do not have permission to register students.');
        }
        if ($action !== 'create' && !in_array($action, $studentActions, true)) {
            http_response_code(400);
            exit('Unknown student action.');
        }
        if ($action !== 'create' && !$canManageStudent) {
            http_response_code(403);
            exit('You do not have permission to change student records.');
        }
        $includeArchived = $action === 'restore';
        if ($action !== 'create' && (!$studentId || !can_access_student($pdo, $user, (int)$studentId, $includeArchived))) {
            http_response_code(404);
            exit('Student record not found.');
        }

    $branchId = null;
    $branchAllowed = true;
    $currentBranch = false;
    if ($action === 'update') {
        $currentBranchQuery = $pdo->prepare('SELECT branch_id FROM students WHERE id=? AND deleted_at IS NULL');
        $currentBranchQuery->execute([$studentId]);
        $currentBranch = $currentBranchQuery->fetchColumn();
    }
    if (in_array($action, ['create', 'update'], true)) {
        $branchInput = trim((string)($_POST['branch_id'] ?? ''));
        $branchId = $branchInput === '' ? null : filter_var($branchInput, FILTER_VALIDATE_INT);
        $branchAllowed = $branchInput === ''
            ? ($role === 'super_admin' || ($action === 'update' && $role === 'instructor' && $currentBranch === null))
            : (is_int($branchId) && $branchId > 0);
        if ($role === 'dojo_admin' && $action === 'create') {
            $branchId = !empty($user['branch_id']) ? (int)$user['branch_id'] : null;
            $branchAllowed = $branchId !== null;
        }
        if ($branchId !== null && $branchAllowed) {
            $branchCheck = $pdo->prepare('SELECT status FROM dojo_branches WHERE id=?');
            $branchCheck->execute([$branchId]);
            $branchStatus = $branchCheck->fetchColumn();
            $branchAllowed = $branchStatus === 'active'
                || ($action === 'update' && $currentBranch !== false && $currentBranch !== null && (int)$currentBranch === (int)$branchId);
        }
    }

    $studentScopeSql = '';
    $studentScopeParams = [];
    if ($role === 'dojo_admin') {
        $studentScopeSql = ' AND branch_id=?';
        $studentScopeParams[] = $user['branch_id'] ?? 0;
    } elseif ($role === 'instructor') {
        $studentScopeSql = ' AND EXISTS(SELECT 1 FROM class_students cs JOIN classes c ON c.id=cs.class_id WHERE cs.student_id=students.id AND c.instructor_id=?)';
        $studentScopeParams[] = $user['instructor_id'] ?? 0;
    }

    if ($action === 'set_status') {
        $status = (string)($_POST['membership_status'] ?? '');
        if (!in_array($status, ['active', 'inactive', 'suspended'], true)) {
            $error = 'Choose a valid student status.';
        } else {
            $update = $pdo->prepare('UPDATE students SET membership_status=? WHERE id=? AND deleted_at IS NULL' . $studentScopeSql);
            $params = array_merge([$status, $studentId], $studentScopeParams);
            $update->execute($params);
            flash($update->rowCount() ? 'Student status updated.' : 'No matching student was updated.', $update->rowCount() ? 'success' : 'error');
            header('Location: index.php?page=students');
            exit;
        }
    } elseif ($action === 'update') {
        $name = trim((string)($_POST['full_name'] ?? ''));
        $email = trim((string)($_POST['email'] ?? ''));
        $gender = (string)($_POST['gender'] ?? '');
        $dateOfBirth = trim((string)($_POST['date_of_birth'] ?? ''));
        $date = $dateOfBirth === '' ? null : DateTimeImmutable::createFromFormat('!Y-m-d', $dateOfBirth);
        if ($name === '' || ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) || ($gender !== '' && !in_array($gender, ['Female', 'Male', 'Other'], true)) || ($dateOfBirth !== '' && (!$date || $date->format('Y-m-d') !== $dateOfBirth)) || !$branchAllowed) {
            $error = 'Check the student name, email, gender, date of birth, and branch.';
        } else {
            $branchConflict = false;
            $branchChanged = $currentBranch === false
                || ($currentBranch === null ? $branchId !== null : (int)$currentBranch !== (int)$branchId);
            if ($branchChanged) {
                $enrollmentSql = "SELECT COUNT(*) FROM class_students cs JOIN classes c ON c.id=cs.class_id WHERE cs.student_id=? AND c.status='active' AND c.branch_id IS NOT NULL";
                $enrollmentParams = [$studentId];
                if ($branchId !== null) {
                    $enrollmentSql .= ' AND c.branch_id<>?';
                    $enrollmentParams[] = $branchId;
                }
                $enrollmentCheck = $pdo->prepare($enrollmentSql);
                $enrollmentCheck->execute($enrollmentParams);
                $branchConflict = (int)$enrollmentCheck->fetchColumn() > 0;
            }
            if ($branchConflict) {
                $error = 'Remove this student from active classes in other branches before transferring the student.';
                if ($role === 'instructor') {
                    $error .= ' Ask an administrator to remove the incompatible class enrollment if you cannot manage that class roster.';
                }
            } else {
            $sql = 'UPDATE students SET full_name=?,gender=?,date_of_birth=?,nationality=?,phone=?,email=?,address=?,parent_name=?,parent_contact=?,emergency_contact=?,branch_id=? WHERE id=? AND deleted_at IS NULL' . $studentScopeSql;
            $params = [
                $name, $gender ?: null, $dateOfBirth ?: null, trim((string)($_POST['nationality'] ?? '')) ?: null,
                trim((string)($_POST['phone'] ?? '')) ?: null, $email ?: null, trim((string)($_POST['address'] ?? '')) ?: null,
                trim((string)($_POST['parent_name'] ?? '')) ?: null, trim((string)($_POST['parent_contact'] ?? '')) ?: null,
                trim((string)($_POST['emergency_contact'] ?? '')) ?: null, $branchId ?: null, $studentId,
            ];
            $params = array_merge($params, $studentScopeParams);
            try {
                $pdo->beginTransaction();
                $studentUpdate = $pdo->prepare($sql);
                $studentUpdate->execute($params);
                if ($branchChanged && $studentUpdate->rowCount() !== 1) {
                    $pdo->rollBack();
                    $error = 'The student record changed before this update. Reload it and try again.';
                } else {
                    if ($branchChanged) {
                        $pdo->prepare("UPDATE users SET branch_id=? WHERE student_id=? AND role_id=(SELECT id FROM roles WHERE code='student_parent')")
                            ->execute([$branchId, $studentId]);
                    }
                    $pdo->commit();
                    flash('Student record updated.');
                    header('Location: index.php?page=students');
                    exit;
                }
            } catch (PDOException $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Danketsu student update failed: ' . $exception->getMessage());
                $error = 'The student could not be updated. Check for a duplicate email address.';
            }
            }
        }
    } elseif ($action === 'update_karateka_details') {
        $beltAwardedOn = trim((string)($_POST['current_belt_awarded_on'] ?? ''));
        $beltAwardedDate = $beltAwardedOn === '' ? null : DateTimeImmutable::createFromFormat('!Y-m-d', $beltAwardedOn);
        $details = [];
        $detailsTooLong = false;
        foreach ($karatekaTextFields as $field => [$label, $maxLength, $inputType]) {
            $value = trim((string)($_POST[$field] ?? ''));
            if (mb_strlen($value) > $maxLength) {
                $detailsTooLong = true;
            }
            $details[$field] = $value !== '' ? $value : null;
        }
        if (($beltAwardedOn !== '' && (!$beltAwardedDate || $beltAwardedDate->format('Y-m-d') !== $beltAwardedOn)) || $detailsTooLong) {
            $error = 'Check the belt award date and ensure each detail is within its maximum length.';
        } else {
            $sql = 'UPDATE students SET current_belt_awarded_on=?,current_belt_awarded_by=?,province=?,district=?,sector=?,cell=?,village=?,education_level=?,occupation=?,employer_name=?,employer_address=?,employer_phone=?,emergency_contact_name=?,emergency_contact_relationship=?,emergency_contact_phone=? WHERE id=? AND deleted_at IS NULL' . $studentScopeSql;
            $params = array_merge([$beltAwardedOn ?: null], array_values($details), [$studentId]);
            $params = array_merge($params, $studentScopeParams);
            try {
                $pdo->prepare($sql)->execute($params);
                flash('Karateka information updated.');
                header('Location: index.php?page=students&profile=' . (int)$studentId);
                exit;
            } catch (PDOException $exception) {
                error_log('Danketsu karateka information update failed: ' . $exception->getMessage());
                $error = 'The karateka information could not be saved.';
            }
        }
    } elseif ($action === 'archive') {
        $archive = $pdo->prepare('UPDATE students SET deleted_at=NOW() WHERE id=? AND deleted_at IS NULL' . $studentScopeSql);
        $archive->execute(array_merge([$studentId], $studentScopeParams));
        if ($archive->rowCount() === 1) {
            flash('Student archived. Their history, documents, and linked account were retained.');
            header('Location: index.php?page=students&archived=1');
        } else {
            flash('The student could not be archived.', 'error');
            header('Location: index.php?page=students');
        }
        exit;
    } elseif ($action === 'restore') {
        $restore = $pdo->prepare('UPDATE students SET deleted_at=NULL WHERE id=? AND deleted_at IS NOT NULL' . $studentScopeSql);
        $restore->execute(array_merge([$studentId], $studentScopeParams));
        if ($restore->rowCount() === 1) {
            flash('Student restored.');
            header('Location: index.php?page=students&profile=' . (int)$studentId);
        } else {
            flash('The student could not be restored.', 'error');
            header('Location: index.php?page=students&archived=1');
        }
        exit;
    } elseif ($action === 'create') {
        $name = trim((string)($_POST['full_name'] ?? ''));
        $email = trim((string)($_POST['email'] ?? ''));
        $gender = (string)($_POST['gender'] ?? '');
        $dateOfBirth = trim((string)($_POST['date_of_birth'] ?? ''));
        $date = $dateOfBirth === '' ? null : DateTimeImmutable::createFromFormat('!Y-m-d', $dateOfBirth);
        $belt = (string)($_POST['belt_rank'] ?? 'White Belt');
        if ($name === '' || ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) || ($gender !== '' && !in_array($gender, ['Female', 'Male', 'Other'], true)) || ($dateOfBirth !== '' && (!$date || $date->format('Y-m-d') !== $dateOfBirth)) || !in_array($belt, $belts, true) || !$branchAllowed) {
            $error = 'Check the required name and optional email, gender, date, belt, and branch fields.';
        } else {
            $photoUpload = null;
            if (isset($_FILES['photo']) && (int)($_FILES['photo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                try {
                    $photoUpload = store_student_upload($_FILES['photo'], true);
                } catch (RuntimeException $exception) {
                    $error = $exception->getMessage();
                }
            }
            if ($error === null) {
                try {
                    $pdo->beginTransaction();
                    $insert = $pdo->prepare("INSERT INTO students(student_code,full_name,gender,date_of_birth,nationality,phone,email,address,parent_name,parent_contact,emergency_contact,photo_path,belt_rank,membership_status,branch_id) VALUES('',?,?,?,?,?,?,?,?,?,?,?,?,'active',?)");
                    $insert->execute([
                        $name, $gender ?: null, $dateOfBirth ?: null, trim((string)($_POST['nationality'] ?? '')) ?: null,
                        trim((string)($_POST['phone'] ?? '')) ?: null, $email ?: null, trim((string)($_POST['address'] ?? '')) ?: null,
                        trim((string)($_POST['parent_name'] ?? '')) ?: null, trim((string)($_POST['parent_contact'] ?? '')) ?: null,
                        trim((string)($_POST['emergency_contact'] ?? '')) ?: null, $photoUpload['storage_key'] ?? null, $belt, $branchId ?: null,
                    ]);
                    $id = (int)$pdo->lastInsertId();
                    $code = sprintf('DKK-%s-%04d', date('Y'), $id);
                    $pdo->prepare('UPDATE students SET student_code=? WHERE id=?')->execute([$code, $id]);
                    $pdo->commit();
                    flash('Student ' . $code . ' was registered.');
                    header('Location: index.php?page=students');
                    exit;
                } catch (PDOException $exception) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    if (is_array($photoUpload)) {
                        try {
                            remove_student_upload($photoUpload['storage_key']);
                        } catch (RuntimeException $cleanupException) {
                            error_log('Danketsu failed registration photo cleanup: ' . $cleanupException->getMessage());
                        }
                    }
                    error_log('Danketsu student registration failed: ' . $exception->getMessage());
                    $error = 'The student could not be saved. Check for a duplicate email address.';
                }
            }
        }
    } else {
        http_response_code(400);
        exit('Unknown student action.');
    }
    }
}

$showArchived = $canManageStudent && (string)($_GET['archived'] ?? '') === '1';
$search = trim((string)($_GET['q'] ?? ''));
$filterBelt = trim((string)($_GET['belt'] ?? ''));
$filterStatus = trim((string)($_GET['status'] ?? ''));
$filterBranch = filter_input(INPUT_GET, 'branch', FILTER_VALIDATE_INT);
$where = [$showArchived ? 's.deleted_at IS NOT NULL' : 's.deleted_at IS NULL'];
$params = [];
if ($search !== '') {
    $where[] = '(s.full_name LIKE ? OR s.student_code LIKE ? OR s.email LIKE ?)';
    array_push($params, '%' . $search . '%', '%' . $search . '%', '%' . $search . '%');
}
if ($filterBelt !== '' && in_array($filterBelt, $belts, true)) {
    $where[] = 's.belt_rank=?';
    $params[] = $filterBelt;
}
if (in_array($filterStatus, ['active', 'inactive', 'suspended'], true)) {
    $where[] = 's.membership_status=?';
    $params[] = $filterStatus;
}
if ($admin && $filterBranch) {
    $allowedBranch = false;
    foreach ($branches as $branch) {
        if ((int)$branch['id'] === (int)$filterBranch) {
            $allowedBranch = true;
            break;
        }
    }
    if ($allowedBranch) {
        $where[] = 's.branch_id=?';
        $params[] = $filterBranch;
    }
}
if ($role === 'student_parent') {
    $where[] = 's.id=?';
    $params[] = $user['student_id'] ?? 0;
} elseif ($role === 'dojo_admin') {
    $where[] = 's.branch_id=?';
    $params[] = $user['branch_id'] ?? 0;
} elseif ($role === 'instructor') {
    $where[] = 'EXISTS(SELECT 1 FROM class_students cs JOIN classes c ON c.id=cs.class_id WHERE cs.student_id=s.id AND c.instructor_id=?)';
    $params[] = $user['instructor_id'] ?? 0;
}
$sql = 'SELECT s.*,b.name branch_name,b.status branch_status FROM students s LEFT JOIN dojo_branches b ON b.id=s.branch_id WHERE ' . implode(' AND ', $where) . ' ORDER BY s.created_at DESC LIMIT 100';
$statement = $pdo->prepare($sql);
$statement->execute($params);
$rows = $statement->fetchAll();
$profileId = filter_input(INPUT_GET, 'profile', FILTER_VALIDATE_INT);
$profile = null;
foreach ($rows as $row) {
    if ($profileId && (int)$row['id'] === (int)$profileId) {
        $profile = $row;
        break;
    }
}
$attendanceHistory = [];
$beltHistory = [];
$paymentHistory = [];
$documents = [];
if ($profile) {
    $historyQuery = $pdo->prepare('SELECT class_id,session_date,status,comments FROM attendance WHERE student_id=? ORDER BY session_date DESC LIMIT 12');
    $historyQuery->execute([$profile['id']]);
    $attendanceHistory = $historyQuery->fetchAll();
    $historyQuery = $pdo->prepare('SELECT previous_belt,new_belt,awarded_at,notes FROM belt_history WHERE student_id=? ORDER BY awarded_at DESC LIMIT 12');
    $historyQuery->execute([$profile['id']]);
    $beltHistory = $historyQuery->fetchAll();
    if ($admin || $role === 'student_parent') {
        $historyQuery = $pdo->prepare('SELECT receipt_number,category,amount,currency,payment_date,status FROM payments WHERE student_id=? ORDER BY payment_date DESC LIMIT 12');
        $historyQuery->execute([$profile['id']]);
        $paymentHistory = $historyQuery->fetchAll();
    }
    if (($canManageStudent || $role === 'student_parent') && !$showArchived) {
        $documentQuery = $pdo->prepare('SELECT id,uploaded_by,category,original_name,storage_key,mime_type,byte_size,created_at FROM student_documents WHERE student_id=? ORDER BY created_at DESC,id DESC');
        $documentQuery->execute([$profile['id']]);
        $documents = $documentQuery->fetchAll();
    }
}
?>
<section class="card module-panel">
    <div class="module-toolbar">
        <form method="get" class="search-form"><input type="hidden" name="page" value="students"><span>⌕</span><input class="form-control" name="q" value="<?=e($search)?>" placeholder="Search name, ID or email"><select class="form-select" name="belt"><option value="">All belts</option><?php foreach ($belts as $belt): ?><option value="<?=e($belt)?>" <?=$filterBelt === $belt ? 'selected' : ''?>><?=e($belt)?></option><?php endforeach; ?></select><?php if ($admin): ?><select class="form-select" name="branch"><option value="">All branches</option><?php foreach ($branches as $branch): ?><option value="<?=e($branch['id'])?>" <?=(int)$filterBranch === (int)$branch['id'] ? 'selected' : ''?>><?=e($branch['name'])?></option><?php endforeach; ?></select><?php endif; ?><select class="form-select" name="status"><option value="">All statuses</option><?php foreach (['active', 'inactive', 'suspended'] as $status): ?><option value="<?=e($status)?>" <?=$filterStatus === $status ? 'selected' : ''?>><?=e(ucfirst($status))?></option><?php endforeach; ?></select><?php if ($canManageStudent): ?><select class="form-select" name="archived"><option value="0" <?=$showArchived ? '' : 'selected'?>>Current students</option><option value="1" <?=$showArchived ? 'selected' : ''?>>Archived students</option></select><?php endif; ?><button class="btn btn-outline-secondary">Filter</button></form>
        <span class="result-count"><?=count($rows)?> students</span>
    </div>
    <?php if ($error): ?><div class="alert alert-danger"><?=e($error)?></div><?php endif; ?>
    <?php if ($admin): ?>
        <details class="add-form" <?=isset($_GET['new']) || ($error && $action === 'create') ? 'open' : ''?>><summary class="btn btn-primary">＋ Register student</summary>
            <form method="post" enctype="multipart/form-data" class="inline-form"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="create">
                <label>Full name<input class="form-control" name="full_name" required maxlength="150"></label>
                <label>Karateka photo<input class="form-control" name="photo" type="file" accept="image/jpeg,image/png,image/webp"><small>Optional · JPEG, PNG, or WebP · max 5 MB</small></label>
                <label>Gender<select class="form-select" name="gender"><option value="">Select</option><?php foreach (['Female', 'Male', 'Other'] as $gender): ?><option><?=e($gender)?></option><?php endforeach; ?></select></label>
                <label>Date of birth<input class="form-control" type="date" name="date_of_birth"></label>
                <label>Nationality<input class="form-control" name="nationality" maxlength="80"></label>
                <label>Phone<input class="form-control" name="phone" type="tel" maxlength="40"></label>
                <label>Email<input class="form-control" name="email" type="email" maxlength="160"></label>
                <label>Address<input class="form-control" name="address" maxlength="1000"></label>
                <label>Parent / guardian<input class="form-control" name="parent_name" maxlength="150"></label>
                <label>Guardian contact<input class="form-control" name="parent_contact" maxlength="40"></label>
                <label>Emergency contact<input class="form-control" name="emergency_contact" maxlength="40"></label>
                <label>Current belt<select class="form-select" name="belt_rank"><?php foreach ($belts as $belt): ?><option><?=e($belt)?></option><?php endforeach; ?></select></label>
                <label>Branch<select class="form-select" name="branch_id"><option value="">Unassigned</option><?php foreach ($branches as $branch): ?><option value="<?=e($branch['id'])?>"><?=e($branch['name'])?></option><?php endforeach; ?></select></label>
                <button class="btn btn-primary">Save student</button>
            </form>
        </details>
    <?php endif; ?>
    <?php if ($profile): ?>
        <article class="student-profile">
            <div class="panel-heading student-profile-heading">
                <?php if (!$showArchived && !empty($profile['photo_path'])): ?><img class="student-photo-large" src="index.php?page=student-photo&amp;id=<?=e($profile['id'])?>" alt="<?=e($profile['full_name'])?>"><?php else: ?><span class="student-photo-placeholder"><?=e(mb_strtoupper(mb_substr($profile['full_name'], 0, 1)))?></span><?php endif; ?>
                <div class="student-profile-title"><h3><?=e($profile['full_name'])?><?=$showArchived ? ' · Archived' : ''?></h3><p><?=e($profile['student_code'])?> · <?=e($profile['belt_rank'])?> · <?=e(ucfirst($profile['membership_status']))?></p></div><a class="text-link" href="index.php?page=students<?=$showArchived ? '&amp;archived=1' : ''?>">Close profile ×</a>
            </div>
            <div class="profile-facts"><span><b>Gender</b><?=e($profile['gender'] ?: '—')?></span><span><b>Date of birth</b><?=e($profile['date_of_birth'] ?: '—')?></span><span><b>Nationality</b><?=e($profile['nationality'] ?: '—')?></span><span><b>Phone</b><?=e($profile['phone'] ?: '—')?></span><span><b>Email</b><?=e($profile['email'] ?: '—')?></span><span><b>Address</b><?=e($profile['address'] ?: '—')?></span><span><b>Branch</b><?=e($profile['branch_name'] ?: '—')?></span><span><b>Guardian</b><?=e($profile['parent_name'] ?: '—')?></span><span><b>Guardian contact</b><?=e($profile['parent_contact'] ?: '—')?></span><span><b>Emergency contact</b><?=e($profile['emergency_contact'] ?: '—')?></span></div>
            <section class="student-file-panel">
                <div class="panel-heading"><div><h4>Additional karateka information</h4><p>Complete these details after the initial registration.</p></div></div>
                <div class="profile-facts">
                    <span><b>Current belt awarded on</b><?=e($profile['current_belt_awarded_on'] ?: '—')?></span>
                    <?php foreach ($karatekaTextFields as $field => [$label, $maxLength, $inputType]): $value = $profile[$field] ?? ''; if ($field === 'emergency_contact_phone' && $value === '') { $value = $profile['emergency_contact'] ?? ''; } ?>
                        <span><b><?=e($label)?></b><?=e($value ?: '—')?></span>
                    <?php endforeach; ?>
                </div>
                <?php if ($canManageStudent && !$showArchived): ?>
                    <details class="add-form karateka-details-form" <?=($error && $action === 'update_karateka_details') ? 'open' : ''?>>
                        <summary class="btn btn-outline-secondary">Add or edit karateka information</summary>
                        <form method="post" class="inline-form">
                            <input type="hidden" name="csrf" value="<?=e(csrf_token())?>">
                            <input type="hidden" name="action" value="update_karateka_details">
                            <input type="hidden" name="student_id" value="<?=e($profile['id'])?>">
                            <label>Current belt awarded on<input class="form-control" type="date" name="current_belt_awarded_on" value="<?=e($profile['current_belt_awarded_on'] ?? '')?>"></label>
                            <?php foreach ($karatekaTextFields as $field => [$label, $maxLength, $inputType]): ?>
                                <?php $value = $profile[$field] ?? ($field === 'emergency_contact_phone' ? ($profile['emergency_contact'] ?? '') : ''); ?>
                                <label><?=e($label)?><input class="form-control" type="<?=e($inputType)?>" name="<?=e($field)?>" value="<?=e($value)?>" maxlength="<?=e($maxLength)?>"></label>
                            <?php endforeach; ?>
                            <button class="btn btn-primary">Save karateka information</button>
                        </form>
                    </details>
                <?php endif; ?>
            </section>
            <?php if (($canManageStudent || $role === 'student_parent') && !$showArchived): ?>
                <section class="student-file-panel">
                    <h4>Karateka photo</h4>
                    <form method="post" enctype="multipart/form-data" class="student-file-form">
                        <input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="update_photo"><input type="hidden" name="student_id" value="<?=e($profile['id'])?>">
                        <label>Upload or replace photo<input class="form-control" name="photo" type="file" accept="image/jpeg,image/png,image/webp" required></label>
                        <button class="btn btn-outline-secondary">Save photo</button>
                    </form>
                    <?php if (!empty($profile['photo_path'])): ?><form method="post" class="student-file-delete" onsubmit="return confirm('Remove this student photo?')"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="delete_photo"><input type="hidden" name="student_id" value="<?=e($profile['id'])?>"><button class="btn btn-outline-danger">Remove photo</button></form><?php endif; ?>
                </section>
                <section class="student-file-panel">
                    <div class="panel-heading"><div><h4>Student documents</h4><p>Membership cards, certificates, identity, medical, consent, competition, and other PDF or image files.</p></div></div>
                    <form method="post" enctype="multipart/form-data" class="student-file-form">
                        <input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="upload_document"><input type="hidden" name="student_id" value="<?=e($profile['id'])?>">
                        <label>Document type<select class="form-select" name="category" required><?php foreach ($documentCategories as $category => $label): ?><option value="<?=e($category)?>"><?=e($label)?></option><?php endforeach; ?></select></label>
                        <label>Choose file<input class="form-control" name="document" type="file" accept="application/pdf,image/jpeg,image/png,image/webp" required><small>PDF, JPEG, PNG, or WebP · max 10 MB</small></label>
                        <button class="btn btn-primary">Upload document</button>
                    </form>
                    <?php if ($documents): ?>
                        <div class="student-documents-list">
                            <?php foreach ($documents as $document): ?>
                                <div class="student-document-item">
                                    <div class="student-document-info">
                                        <b><?=e($document['original_name'])?></b>
                                        <small><?=e($documentCategories[$document['category']] ?? 'Other')?> · <?=e(number_format(max(1, (int)ceil((int)$document['byte_size'] / 1024))))?> KB · <?=e(date('M j, Y', strtotime($document['created_at'])))?></small>
                                        <span class="student-document-links"><a href="index.php?page=student-document&amp;id=<?=e($document['id'])?>" target="_blank" rel="noopener">View</a><a href="index.php?page=student-document&amp;id=<?=e($document['id'])?>&amp;download=1">Download</a></span>
                                    </div>
                                    <?php if ($canManageStudent || (int)$document['uploaded_by'] === (int)$user['id']): ?>
                                        <details class="student-document-edit"><summary class="btn btn-outline-secondary">Replace</summary>
                                            <form method="post" enctype="multipart/form-data" class="student-file-form">
                                                <input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="replace_document"><input type="hidden" name="student_id" value="<?=e($profile['id'])?>"><input type="hidden" name="document_id" value="<?=e($document['id'])?>">
                                                <label>Document type<select class="form-select" name="category" required><?php foreach ($documentCategories as $category => $label): ?><option value="<?=e($category)?>" <?=$document['category'] === $category ? 'selected' : ''?>><?=e($label)?></option><?php endforeach; ?></select></label>
                                                <label>Replacement file<input class="form-control" name="document" type="file" accept="application/pdf,image/jpeg,image/png,image/webp" required></label>
                                                <button class="btn btn-outline-secondary">Save replacement</button>
                                            </form>
                                        </details>
                                        <form method="post" class="student-file-delete" onsubmit="return confirm('Delete this document permanently?')"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="delete_document"><input type="hidden" name="student_id" value="<?=e($profile['id'])?>"><input type="hidden" name="document_id" value="<?=e($document['id'])?>"><button class="btn btn-outline-danger">Delete</button></form>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?><p class="muted student-documents-empty">No student documents have been uploaded.</p><?php endif; ?>
                </section>
            <?php endif; ?>
            <?php if ($canManageStudent && !$showArchived): ?>
                <details class="add-form" <?=($error && $action === 'update') ? 'open' : ''?>><summary class="btn btn-outline-secondary">Edit student details</summary>
                    <form method="post" class="inline-form"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="update"><input type="hidden" name="student_id" value="<?=e($profile['id'])?>">
                        <?php foreach (['full_name' => 'Full name', 'gender' => 'Gender', 'date_of_birth' => 'Date of birth', 'nationality' => 'Nationality', 'phone' => 'Phone', 'email' => 'Email', 'address' => 'Address', 'parent_name' => 'Parent / guardian', 'parent_contact' => 'Guardian contact', 'emergency_contact' => 'Emergency contact'] as $field => $label): ?>
                            <label><?=e($label)?><?php if ($field === 'gender'): ?><select class="form-select" name="gender"><option value="">Select</option><?php foreach (['Female', 'Male', 'Other'] as $gender): ?><option <?=($profile[$field] ?? '') === $gender ? 'selected' : ''?>><?=e($gender)?></option><?php endforeach; ?></select><?php else: ?><input class="form-control" name="<?=e($field)?>" type="<?=$field === 'date_of_birth' ? 'date' : ($field === 'email' ? 'email' : 'text')?>" value="<?=e($profile[$field] ?? '')?>" <?=$field === 'full_name' ? 'required' : ''?> maxlength="1000"><?php endif; ?></label>
                        <?php endforeach; ?>
                        <label>Branch<select class="form-select" name="branch_id"><?php if ($role === 'super_admin'): ?><option value="" <?=empty($profile['branch_id']) ? 'selected' : ''?>>Unassigned</option><?php elseif ($role === 'instructor' && empty($profile['branch_id'])): ?><option value="" selected>Unassigned (current)</option><?php endif; ?><?php if (!empty($profile['branch_id']) && ($profile['branch_status'] ?? '') !== 'active'): ?><option value="<?=e($profile['branch_id'])?>" selected><?=e($profile['branch_name'])?> (inactive — current)</option><?php endif; ?><?php foreach ($editableBranches as $branch): ?><option value="<?=e($branch['id'])?>" <?=(int)$profile['branch_id'] === (int)$branch['id'] ? 'selected' : ''?>><?=e($branch['name'])?></option><?php endforeach; ?></select></label>
                        <button class="btn btn-primary">Update details</button>
                    </form>
                </details>
                <form method="post" class="status-form"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="set_status"><input type="hidden" name="student_id" value="<?=e($profile['id'])?>"><label>Membership status<select class="form-select" name="membership_status"><?php foreach (['active', 'inactive', 'suspended'] as $status): ?><option value="<?=e($status)?>" <?=$profile['membership_status'] === $status ? 'selected' : ''?>><?=e(ucfirst($status))?></option><?php endforeach; ?></select></label><button class="btn btn-outline-secondary">Update status</button></form>
                <form method="post" class="status-form" onsubmit="return confirm('Archive this student? Their history, files, and linked accounts will be retained.')"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="archive"><input type="hidden" name="student_id" value="<?=e($profile['id'])?>"><button class="btn btn-outline-danger">Archive student</button></form>
            <?php elseif ($canManageStudent && $showArchived): ?>
                <form method="post" class="status-form"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="restore"><input type="hidden" name="student_id" value="<?=e($profile['id'])?>"><button class="btn btn-primary">Restore student</button></form>
            <?php endif; ?>
            <div class="profile-history">
                <section><h4>Attendance history</h4><?php if ($attendanceHistory): foreach ($attendanceHistory as $item): ?><p><?=e($item['session_date'])?> · <?=e(ucfirst($item['status']))?></p><?php endforeach; else: ?><p class="muted">No attendance records yet.</p><?php endif; ?></section>
                <section><h4>Belt history</h4><?php if ($beltHistory): foreach ($beltHistory as $item): ?><p><?=e($item['awarded_at'])?> · <?=e($item['previous_belt'] ?: 'New member')?> → <?=e($item['new_belt'])?></p><?php endforeach; else: ?><p class="muted">No approved promotions yet.</p><?php endif; ?></section>
                <?php if ($admin || $role === 'student_parent'): ?><section><h4>Payment history</h4><?php if ($paymentHistory): foreach ($paymentHistory as $item): ?><p><?=e($item['payment_date'])?> · <?=e($item['receipt_number'])?> · <?=e($item['currency'])?> <?=e(number_format((float)$item['amount'], 2))?></p><?php endforeach; else: ?><p class="muted">No payment records available.</p><?php endif; ?></section><?php endif; ?>
            </div>
        </article>
    <?php endif; ?>
    <?php if ($rows): ?>
        <div class="table-responsive table-scroll"><table class="table table-hover align-middle mb-0"><thead><tr><th>STUDENT</th><th>STUDENT ID</th><th>BELT RANK</th><th>BRANCH</th><th>JOINED</th><th>STATUS</th><th>PROFILE</th></tr></thead><tbody>
        <?php foreach ($rows as $student): ?><tr><td><span class="table-person"><?php if (!$showArchived && !empty($student['photo_path'])): ?><img class="avatar student-avatar" src="index.php?page=student-photo&amp;id=<?=e($student['id'])?>" alt=""><?php else: ?><span class="avatar pale"><?=e(mb_strtoupper(mb_substr($student['full_name'], 0, 1)))?></span><?php endif; ?><b><?=e($student['full_name'])?></b></span></td><td class="mono"><?=e($student['student_code'])?></td><td><span class="badge bg-light text-secondary border"><?=e($student['belt_rank'] ?: 'White Belt')?></span></td><td><?=e($student['branch_name'] ?: '—')?></td><td><?=e(date('M j, Y', strtotime($student['created_at'])))?></td><td><span class="badge rounded-pill <?=e(status_badge_class($student['membership_status']))?>"><?=e(ucfirst($student['membership_status']))?></span></td><td><a class="text-link" href="index.php?page=students&profile=<?=e($student['id'])?><?=$showArchived ? '&amp;archived=1' : ''?>">View profile</a></td></tr><?php endforeach; ?>
        </tbody></table></div>
    <?php else: ?><div class="empty-state"><div class="empty-symbol">♙</div><h3>No student records found</h3><p><?=$showArchived ? 'No archived students match these filters.' : 'Add a student or adjust the search filters.'?></p></div><?php endif; ?>
</section>
