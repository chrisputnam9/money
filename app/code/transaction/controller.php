<?php
namespace MCPI;

use Exception;

/**
 * Transaction Controller
 */
class Transaction_Controller extends Core_Controller_Abstract
{

    const DIR_UPLOAD = DIR_UPLOAD . 'transaction' . DS;
    const DIR_FILE = DIR_TMP . 'file' . DS;

    const ALLOWED_FORM_FIELDS = [
        'id',
        'account_to',
        'account_from',
        'account_to_other',
        'account_from_other',
        'amount',
        'amount_other',
        'category',
        'date_occurred',
        'classification',
        'notes',
        'image',
        'file',
        'app_window',
        'ignore_duplicates',
    ];

    const ALLOWED_SAVE_COLUMNS = [
        'id',
        'account_to',
        'account_from',
        'amount',
        'category',
        'date_occurred',
        'classification',
        'notes',
        'image',
        'file',
    ];

    /**
     * Validate a plain filename (no directory separators, no traversal, allowed extension).
     */
    public static function sanitizeFilename($filename, $allowed_extensions = ['txt', 'png', 'jpg', 'jpeg', 'gif'])
    {
        if (!is_string($filename) || $filename === '' || strpos($filename, "\0") !== false)
        {
            return false;
        }
        if (basename($filename) !== $filename)
        {
            return false;
        }
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]*$/', $filename))
        {
            return false;
        }
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if (!in_array($ext, $allowed_extensions, true))
        {
            return false;
        }
        return $filename;
    }

    /**
     * Resolve a filename strictly within a base directory using realpath() confinement.
     */
    public static function resolveSafePath($filename, $base_dir, $allowed_extensions = ['txt', 'png', 'jpg', 'jpeg', 'gif'])
    {
        $clean = self::sanitizeFilename($filename, $allowed_extensions);
        if ($clean === false)
        {
            return false;
        }
        $real_base = realpath($base_dir);
        if ($real_base === false || !is_dir($real_base))
        {
            return false;
        }
        $candidate = $real_base . DIRECTORY_SEPARATOR . $clean;
        $real_path = realpath($candidate);
        if ($real_path === false || !is_file($real_path))
        {
            return false;
        }
        $prefix = rtrim($real_base, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if (strpos($real_path, $prefix) !== 0)
        {
            return false;
        }
        return $real_path;
    }

    /**
     * Filter untrusted GET/POST data to explicitly allowlisted form fields.
     */
    public static function filterFormInput($source)
    {
        if (!is_array($source))
        {
            return [];
        }
        $filtered = [];
        foreach (self::ALLOWED_FORM_FIELDS as $field)
        {
            if (!array_key_exists($field, $source))
            {
                continue;
            }
            $value = $source[$field];
            if (!is_scalar($value) && !is_null($value))
            {
                continue;
            }
            if ($field === 'image')
            {
                $clean = self::sanitizeFilename((string) $value, ['png', 'jpg', 'jpeg', 'gif']);
                $filtered[$field] = $clean === false ? '' : $clean;
            }
            elseif ($field === 'file')
            {
                $clean = self::sanitizeFilename((string) $value, ['txt']);
                $filtered[$field] = $clean === false ? '' : $clean;
            }
            else
            {
                $filtered[$field] = $value;
            }
        }
        return $filtered;
    }

    /**
     * Filter a transaction payload strictly to writable database columns.
     */
    public static function filterSaveData($data)
    {
        if (!is_array($data))
        {
            return [];
        }
        $filtered = [];
        foreach (self::ALLOWED_SAVE_COLUMNS as $column)
        {
            if (!array_key_exists($column, $data))
            {
                continue;
            }
            $value = $data[$column];
            if (!is_scalar($value) && !is_null($value))
            {
                continue;
            }
            if ($column === 'image')
            {
                $clean = self::sanitizeFilename((string) $value, ['png', 'jpg', 'jpeg', 'gif']);
                $filtered[$column] = $clean === false ? '' : $clean;
            }
            elseif ($column === 'file')
            {
                $clean = self::sanitizeFilename((string) $value, ['txt']);
                $filtered[$column] = $clean === false ? '' : $clean;
            }
            else
            {
                $filtered[$column] = $value;
            }
        }
        return $filtered;
    }

    /**
     * Verify CSRF token on cookie-authenticated POST requests.
     */
    protected static function requireCsrf($request, $response)
    {
        if ($request->api_request)
        {
            return;
        }
        $token = isset($_POST['csrf_token']) ? $_POST['csrf_token'] : null;
        if (!Login_Helper::verifyCsrfToken($token))
        {
            $response->fail('Invalid or missing CSRF token.', '403');
        }
    }

    static public function route()
    {
        $request = self::getRequest();
        $response = self::getResponse();
        $budget_menu = self::getBudgetMenu();

        if ($request->index(0,'transaction'))
        {
            $transaction_model = new Transaction_Model();
            $response->main_data['show_menu'] = true;

            // List
            if (empty($request->index(1)) or $request->index(1,'list'))
            {
                $response->menu['transaction']['class'] = 'active';
                $response->main_data['show_transaction_buttons'] = true;
                self::getDateFilter()->enable();
                self::getBudgetMenu()->enable();

				$transactions = array_values($transaction_model->getListing());

				// CSV Download
				if ($request->get('type') === 'csv') {
					header('Content-Type: text/csv; utf-8');
					header("Content-Disposition: attachment; filename=transactions.csv");
					header("Pragma: no-cache");
					header("Expires: 0");
					$out = fopen('php://output', 'w');
					$csv = ob_get_clean();
					fputcsv($out, array_keys($transactions[0]));
					foreach ($transactions as $transaction) {
						fputcsv($out, $transaction);
					}
					fclose($out);
					die;
				}

				// HTML Output
                $response->body_template = 'transaction_list';
                $response->body_data = [
                    'category' => $transaction_model->getCategory(),
                    'show_all_url' => $request->url(null, ['category' => null]),
                    'csv_url' => $request->url(null, ['type' => 'csv']),
                    'transactions' => $transactions,
                ];
            }

            // Authenticated Image View
            if ($request->index(1, 'image-view'))
            {
                $filename = $request->get('file') ?: $request->get('image');
                $resolved = self::resolveSafePath($filename, self::DIR_UPLOAD, ['png', 'jpg', 'jpeg', 'gif']);
                if ($resolved === false)
                {
                    $response->fail('Image not found.', '404');
                }
                $mime = function_exists('mime_content_type') ? mime_content_type($resolved) : 'image/png';
                $allowed_mimes = ['image/png', 'image/jpeg', 'image/gif'];
                if (!in_array($mime, $allowed_mimes, true))
                {
                    $response->fail('Unsupported image type.', '404');
                }
                header('Content-Type: ' . $mime);
                header('X-Content-Type-Options: nosniff');
                header('Cache-Control: private, max-age=86400');
                header('Content-Length: ' . filesize($resolved));
                readfile($resolved);
                exit;
            }

            // Image Form?
            if ($request->index(1,'image'))
            {
                if ($request->file('image'))
                {
                    self::requireCsrf($request, $response);
                    self::processImage($request->file('image'), $response);
                }

                $response->body_template = 'transaction_image';
            }

            // Text Form?
            if ($request->index(1,'text'))
            {
                $extra_data = [];
                $text = false;
                $action = 'render';

                if ($request->post('text'))
                {
                    self::requireCsrf($request, $response);
                    $text = $request->post('text');
                }
                else
                {
                    $data = $request->body;
                    $page_title = $data['page_title'];
                    $page_url = $data['page_url'];
                    $text = $data['selection'];

                    $extra_data['notes'] = "Page:\n$page_title\n\n";
                    $extra_data['notes'].= "URL:\n$page_url";

                    if (!empty($data['app_window']))
                    {
                        $extra_data['app_window'] = 1;
                    }
                }

                if (!empty($text))
                {
                    self::processText($text, $response, $extra_data);
                }

                $response->body_template = 'transaction_text';
            }

            // Standard Form?
            if ($request->index(1,'form'))
            {


                // Start with defaults
                $body_data = [
                    // Will change if editing
                    'form_title' => 'New Transaction',
					'are_duplicates' => '',
                ];

                // posted data? try to save
                if ($request->post())
                {
                    self::requireCsrf($request, $response);
                    $body_data["duplicates"] = self::processForm($request, $response);
                }

                // Load from DB if applicable
                $id = $request->get('id');
                if ($id)
                {
                    $db_data = Transaction_Model::getById($id);
                    if (empty($db_data[$id]))
                    {
                        $response->fail("Transaction id '$id' not found.", '404');
                    }
                    else
                    {
                        $body_data['form_title'] = 'Edit Transaction';
                        $body_data = array_merge($body_data, $db_data[$id]);
                        $body_data['repeat'] = Transaction_Recurrance_Controller::getFormData($id);
                    }
                }

                // Merge in allowlisted GET data
                if ($request->get())
                {
                    $body_data = array_merge($body_data, self::filterFormInput($_GET));
                }

                // Merge in allowlisted POST data
                if ($request->post())
                {
                    $body_data = array_merge($body_data, self::filterFormInput($_POST));

                    // Keep custom amount - it's posted as amount_other
                    if (empty($_POST['amount']))
                    {
                        $body_data['amount'] = $_POST['amount_other'] ?? "";
                    }
                }

                // OCR if applicable
                $image = empty($body_data['image']) ? false : self::sanitizeFilename((string) $body_data['image'], ['png', 'jpg', 'jpeg', 'gif']);
                $file = empty($body_data['file']) ? false : self::sanitizeFilename((string) $body_data['file'], ['txt']);
                $body_data['image'] = $image ? $image : '';
                $body_data['file'] = $file ? $file : '';

                $resolved_image = $image ? self::resolveSafePath($image, self::DIR_UPLOAD, ['png', 'jpg', 'jpeg', 'gif']) : false;
                $resolved_file = $file ? self::resolveSafePath($file, self::DIR_FILE, ['txt']) : false;

                // Warn in the form if the image file is missing
                $body_data['image_missing'] = ($image and $resolved_image === false);

                $body_data['amount_options'] = [];
                if (!empty($body_data['amount']))
                {
                    $amount = number_format((float) $body_data['amount'], 2, '.', '');
                    $body_data['amount_options'][$amount]= [
                        'amount' => $amount,
                    ];
                }

				$option_sort_callbacks = [];

                if ($resolved_image || $resolved_file)
                {
                    // Load from cache (ran on original image)
                    $ocr = new OCR_Model(
                        $resolved_image ? $resolved_image : false,
                        $resolved_file ? $resolved_file : false
                    );
                    $ocr_text = join(EOL, $ocr->getText());
                    $body_data['ocr-text'] = $ocr_text;

                    if (empty($body_data['amount']))
                    {
                        $dollars = $ocr->getDollars();
                        if (!empty($dollars))
                        {
                            $body_data['amount'] = number_format((float) max($dollars), 2, '.', '');

                            $dollars = array_unique($dollars);
                            array_map(function ($amount) {
                                return number_format((float) $amount, 2, '.', '');
                            }, $dollars);
                            rsort($dollars);

                            foreach ($dollars as $amount)
                            {
                                $body_data['amount_options'][$amount] = [
                                    'amount' => $amount
                                ];
                            }
                        }
                    }
                    else
                    {
                        $amount = number_format((float) $body_data['amount'], 2, '.', '');
                        $body_data['amount'] = $amount;
                        $body_data['amount_options'][$amount] = [
                            'amount' => $amount
                        ];
                    }

                    // Use the most recent valid date found (if any)
                    if (empty($body_data['date_occurred']))
                    {
                        $dates = $ocr->getDates();
                        $latest_time = 0;
                        $now = time();
                        if (!empty($dates))
                        {
                            foreach ($dates as $date)
                            {
                                $time = strtotime($date);

                                // Going for latest time found
                                if (false !== $time and $time > $latest_time /*and $time <= $now*/)
                                {
                                    $latest_time = $time;
                                }
                            }
                        }
                        if ($latest_time)
                        {
                            $body_data['date_occurred'] = date('Y-m-d', $latest_time);
                        }
                    }

                    // Account From
                    // Use first valid account found (if any)
                    if (empty($body_data['account_from']))
                    {
                        $account_numbers = $ocr->getPattern('(?<![/\d])(\d{4})(?!\d)', 1);
                        if (!empty($account_numbers))
                        {
                            $account_map = Account_Model::getNumberMap();
                            if (!empty($account_map))
                            {
                                foreach ($account_numbers as $number)
                                {
                                    if (isset($account_map[$number]))
                                    {
                                        $body_data['account_from'] = $account_map[$number]['id'];
                                        break;
                                    }
                                }
                            }
                        }
                    }

                    // Check for valid account names which could indicate
                    //  the transaction recipient
					$account_to_matches = [];
                    if (empty($body_data['account_to']))
                    {
                        $lower_text = strtolower($ocr_text);

						// 0 - group => Bank Account
						// 1 - group => Credit Card
						// 2 - group => Other
                        foreach($transaction_model->getGroupedAccounts()[2]['options'] as $option)
                        {
							$exact_matches = 0;
							$lower_title = strtolower($option['title']);

							// Look for an exact match (loosely - based on word characters)
                            $pattern = $lower_title;
                            $pattern = preg_replace("/[^\w]+/", "\b[^\w]*\b", $pattern);
                            $pattern = "/\b$pattern\b/";
                            if (preg_match_all($pattern, $lower_text, $matches))
                            {
								$exact_matches = count($matches[0]);
                            }

							// Split account title over spaces and punctuation
							$words = preg_split("/[^0-9a-z]/", $lower_title);

							// Note number & percentage of words matched
							$matched_words = [];
							$unmatched_words = [];
							$matched_words_count = 0;
							$matchable_words_count = 0;

							// Note number & percentage of characters matched
							$matched_chars_count = 0;
							$matchable_chars_count = 0;

							foreach ($words as $word)
							{
								// Skip empty strings
								if (strlen($word) < 1) {
									continue;
								}

								$chars = strlen($word);

								$matchable_words_count++;
								$matchable_chars_count+= $chars;

								// Check if we already know it's a match
								if (in_array($word, $matched_words) or $exact_matches > 0) {
									$matched_words_count++;
									$matched_chars_count+= $chars;
									continue;
								}

								if (in_array($word, $unmatched_words)) {
									continue;
								}

								if (preg_match("/\b".$word."\b/", $lower_text)) {
									$matched_words[]= $word;
									$matched_words_count++;
									$matched_chars_count+= $chars;
									continue;
								}

								$unmatched_words[]= $word;
							} // end looping through all words

							$matched_words_percent = empty($matchable_words_count) ? 0 : $matched_words_count / ($matchable_words_count ?? 1);
							$matched_chars_percent = empty($matchable_chars_count) ? 0 : $matched_chars_count / ($matchable_chars_count ?? 1);

							if ($matched_words_count > 0) {
								$account_to_matches[]= [
									'exact_matches' => $exact_matches,
									'matched_words' => $matched_words,
									'matched_words_count' => $matched_words_count,
									'matched_chars_count' => $matched_chars_count,
									'matched_words_percent' => $matched_words_percent,
									'matched_chars_percent' => $matched_chars_percent,
									'option_id' => $option['id'],
									'option' => $option,
								];
							}

                        } // endforeach - looping through all "other" accounts

						if (!empty($account_to_matches)) {

							// Sort by best matches
							usort($account_to_matches, function ($a, $b) {
								if ($a['exact_matches'] !== $b['exact_matches']) {
									return $b['exact_matches'] <=> $a['exact_matches'];
								}
								if ($a['matched_words_count'] !== $b['matched_words_count']) {
									return $b['matched_words_count'] <=> $a['matched_words_count'];
								}
								if ($a['matched_chars_count'] !== $b['matched_chars_count']) {
									return $b['matched_chars_count'] <=> $a['matched_chars_count'];
								}
								if ($a['matched_words_percent'] !== $b['matched_words_percent']) {
									return $b['matched_words_percent'] <=> $a['matched_words_percent'];
								}
								if ($a['matched_chars_percent'] !== $b['matched_chars_percent']) {
									return $b['matched_chars_percent'] <=> $a['matched_chars_percent'];
								}
							});

							if ( false !== strpos($lower_text, '__debug_account_matching__') ) {
								// Show a table output to test out sorting
								echo "<table class='table'><tr>";
									echo "<th>Option</th>";
									echo "<th>Exact Match</th>";
									echo "<th>Matched Words</th>";
									echo "<th>Word # Match</th>";
									echo "<th>Word % Match</th>";
									echo "<th>Char # Match</th>";
									echo "<th>Char % Match</th>";
								echo "</tr>";
								foreach ($account_to_matches as $row) {
									echo "<tr>";
										echo "<td>" . $row['option']['title'] . " (". $row['option_id'] .")</td>";
										echo "<td>" . $row['exact_matches'] . "</td>";
										echo "<td>" . implode(",", $row['matched_words']) . "</td>";
										echo "<td>" . $row['matched_words_count'] . "</td>";
										echo "<td>" . $row['matched_words_percent'] . "</td>";
										echo "<td>" . $row['matched_chars_count'] . "</td>";
										echo "<td>" . $row['matched_chars_percent'] . "</td>";
									echo "</tr>";
								}
								echo "</table>";
							}

							// Set best match and other matches for ordering
							$body_data['account_to'] = $account_to_matches[0]['option_id'];
							$sorted_option_ids = array_column($account_to_matches, 'option_id');
							$sorted_option_ids = array_flip($sorted_option_ids);

							// Sort "Other" accounts 
							$option_sort_callbacks['account_to'][2] = function ($a, $b) use ($sorted_option_ids) {
								$a_id = $a['id'];
								$a_order = isset($sorted_option_ids[$a_id]) ? $sorted_option_ids[$a_id] : null;
								$b_id = $b['id'];
								$b_order = isset($sorted_option_ids[$b_id]) ? $sorted_option_ids[$b_id] : null;

								// Same order index? then sort by name
								if ($a_order === $b_order) {
									return strnatcmp($a['title'], $b['title']);
								}

								// a is a match and b is not
								if ( !is_null($a_order) and is_null($b_order)) {
									return -1;
								}

								// b is a match and a is not
								if ( !is_null($b_order) and is_null($a_order)) {
									return 1;
								}

								// Sort by their order
								return $a_order <=> $b_order;

							};
						}

                    } // End if - auto-detecting account_to

                } // End if - processing image or file

                // Options always needed for template
				$options = $transaction_model->getOptions($body_data, $option_sort_callbacks);

                $body_data = array_merge($body_data, $options);

                // Prep the date for field
                $date = empty($body_data['date_occurred']) ? false : strtotime($body_data['date_occurred']);
                $body_data['date_occurred'] = $date ? date('Y-m-d', $date) : "";

                $body_data['today_datestamp'] = date('Y-m-d');
                $body_data['yesterday_datestamp'] = date('Y-m-d', strtotime('yesterday'));

                if (!isset($body_data["duplicates"]))
                {
                    $body_data["duplicates"] = Transaction_Model::findDuplicates($body_data);
                }

                // If warned about duplicates, then we'll ignore them next time and save anyway when requested
                if (!empty($body_data["duplicates"]))
                {
                    $duplicates = $body_data["duplicates"];
                    $body_data["duplicates"] = [];
                    foreach ($duplicates as $duplicate)
                    {
                        $duplicate['date_formatted'] = date('m/d/y', strtotime($duplicate['date_occurred']));
                        $duplicate['amount_formatted'] = '$' . number_format($duplicate['amount'], 2);
                        $body_data["duplicates"][]= $duplicate;
                    }
                    $body_data["are_duplicates"] = 1;
                }

                $response->body_data = $body_data;
                $response->body_template = 'transaction_form';

            }

            // Delete? (POST only with CSRF protection)
            if ($request->index(1,'delete'))
            {
                if (!$request->is('post'))
                {
                    $response->fail('Method Not Allowed', '405');
                }
                self::requireCsrf($request, $response);

                $id = $request->post('id');
                if ($id)
                {
                    // Allow muliple
                    $id = explode(",", $id);

                    Transaction_Recurrance_Controller::delete($id);

                    Transaction_Model::delete($id);
                }

                // Back to index or close window
                if ($request->post('app_window'))
                {
                    $response->close_window('Transaction Deleted');
                }
                $response->redirect('/transaction/list');
            }

            $response->finalize();
        }
    }

    // Process image submission
    static public function processImage($image, $response)
    {

        $image_filename = strtolower($image['name']);
        if (!preg_match('/\.(png|jpe?g|gif)$/', $image_filename))
            $response->fail('Image must be png, jpg or gif.');

        if (
            !empty($image['error'])
            or empty($image['tmp_name'])
        ){
            $response->fail('Failed to upload image. May be too large. Limit is ' . ini_get('upload_max_filesize') . '.');
        }

        $image_filename = preg_replace('/[^\w\-_.]+/', '-', $image_filename);
        $image_filename = date('Ymd-His_') . $image_filename;

        $dir = self::DIR_UPLOAD;
        if (!is_dir($dir))
            mkdir($dir, 0750, true);

        $original_filepath = $dir . $image_filename;

        $success = move_uploaded_file( $image['tmp_name'], $original_filepath );

        if (!$success)
            $response->fail('Failed to move uploaded file - check permissions');

        $rotated_filename = preg_replace('/\.\w+$/', '_rotated.png', $image_filename);
		$rotated_filepath = $dir . $rotated_filename;

        $resized_filename = preg_replace('/\.\w+$/', '_resized.png', $image_filename);
		$resized_filepath = $dir . $resized_filename;

		self::autoOrientImage($original_filepath, $rotated_filepath);
        unlink($original_filepath);

        try {
            // Run OCR and cache for later
            $ocr = new OCR_Model($rotated_filepath);
            $ocr->getText();
        } catch (Exception $e) {
            $response->fail("Issue processing image: " . $e->getMessage());
        }

        self::shrinkImage($rotated_filepath, $resized_filepath);
        unlink($rotated_filepath);

        $response->redirect('/transaction/form', ['image'=>$resized_filename]);
    }

	// Process text submission
	static public function processText($text, $response, $extra_data=[])
    {
        // Build unique filename based on
        //  - first 10 alphanumeric characters of text
        //  - date/time
        //  - all lowercase
        $alphanumeric = preg_replace('/[^a-z0-9]+/', '', strtolower($text));
        $filename = substr($alphanumeric, 0, 50);
        $filename = date('Ymd-His_') . $filename . '.txt';

        $dir = self::DIR_FILE;
        if (!is_dir($dir))
            mkdir($dir);

        $path = $dir . $filename;

        $success = file_put_contents($path, $text);

        if ($success == false)
            die('Unable to save text to ' . $path);

        $response->redirect('/transaction/form', array_merge($extra_data, ['file'=>$filename]));
    }

	// Auto-orient an image as needed and save to destination
	static function autoOrientImage($source, $destination, $unlink_invalid=true)
	{
		list($image, $info) = self::getImageFromSource($source, $unlink_invalid);

		// Auto-orient the image as needed
		// Suppress warning - some files are just not readable
		$exif = @exif_read_data($source);
		if($exif && isset($exif['Orientation']))
		{
			$orientation = $exif['Orientation'];
			// if there is some rotation necessary
			if($orientation != 1)
			{
				$deg = 0;
				switch ($orientation)
				{
					case 3:
						$deg = 180;
						break;
					case 6:
						$deg = 270;
						break;
					case 8:
						$deg = 90;
						break;
				}
				if ($deg)
				{
					$image = imagerotate($image, $deg, 0);        
				}
			}
		}

		// Will save the image either way, as the new filename is expected
		self::writeImageToFile($image, $destination);
	}

    // Shrink an image
    static function shrinkImage($source, $destination, $unlink_invalid=true)
    {
		list($image, $info) = self::getImageFromSource($source, $unlink_invalid);

        // Size to width 500px
        $width = $info[0];
        $height = $info[1];

        $new_width = 750;
        $new_height = 750;

        if ($width > $new_width or $height > $new_height)
        {
            // Resize whichever is higher to new dimension
            if ($height > $width)
                $new_width = round($width * ($new_height / $height));
            else
                $new_height = round($height * ($new_width / $width));

            $new_image = \imagecreatetruecolor($new_width, $new_height);
            imagecopyresampled($new_image, $image, 0, 0, 0, 0, $new_width, $new_height, $width, $height);
            $image = $new_image;
        }

		return self::writeImageToFile($image, $destination);
    }

	/**
	 * Get an image object from file source
	 *  - check against valid types
	 *  - optionally delete invalid type of file
	 *
	 * @return [GdImage, $info]
	 */
	static function getImageFromSource($source, $unlink_invalid=true)
	{
        $info = getimagesize($source);

        if ($info['mime'] == 'image/jpeg')
            $image = \imagecreatefromjpeg($source);
        elseif ($info['mime'] == 'image/gif')
            $image = \imagecreatefromgif($source);
        elseif ($info['mime'] == 'image/png')
            $image = \imagecreatefrompng($source);
        else
        {
            if ($unlink_invalid)
            {
                unlink($source);
                die('Image must be png, jpg or gif.  Go back and try again.');
            }
            else
                return false;
        }

		return [$image, $info];
	}

	/**
	 * Write an image out to a file destination
	 */
	static function writeImageToFile($image, $destination)
	{
        // Convert to png
        \imagepng($image, $destination, 1);
	}

    // Process main form submission
    static public function processForm($request, $response)
    {
        $data_to_save = $_POST;

        $success = true;
        $app_window = !empty($data_to_save['app_window']);
        unset($data_to_save['app_window']);
        
        // Take care of custom amount
        if (empty($data_to_save['amount']))
        {
            $data_to_save['amount'] = $data_to_save['amount_other'];
        }
        unset($data_to_save['amount_other']);

        // save a new account?
        if (empty($data_to_save['account_from']) and !empty($data_to_save['account_from_other']))
        {
            if (Account_Model::create([
                'title' => trim($data_to_save['account_from_other']),
                'classification' => Account_Model::OTHER
            ]))
            {
                $data_to_save['account_from'] = Account_Model::lastInsertId();
                unset($data_to_save['account_from_other']);
            }
            else
            {
                $success = false;
            }
        }
        else
        {
            unset($data_to_save['account_from_other']);
        }

        // save a new account?
        if (empty($data_to_save['account_to']) and !empty($data_to_save['account_to_other']))
        {
            if (Account_Model::create([
                'title' => trim($data_to_save['account_to_other']),
                'classification' => Account_Model::OTHER
            ]))
            {
                $data_to_save['account_to'] = Account_Model::lastInsertId();
                unset($data_to_save['account_to_other']);
            }
            else
            {
                $success = false;
            }
        }
        else
        {
            unset($data_to_save['account_to_other']);
        }

        $submit = $data_to_save['submit'];
        unset($data_to_save['submit']);

        $repeat = false;
        if (isset($data_to_save['repeat']))
        {
            $repeat = $data_to_save['repeat'];
            unset($data_to_save['repeat']);
        }
         
        $update_children = false;
        if (isset($data_to_save['update_recurrances']))
        {
            $update_children = ($data_to_save['update_recurrances'] == 'yes');
            unset($data_to_save['update_recurrances']);
        }

        $duplicates = Transaction_Model::findDuplicates($data_to_save);
        if (!empty($duplicates))
        {
            return $duplicates;
        }
        unset($data_to_save['ignore_duplicates']);

        $filtered_save_data = self::filterSaveData($data_to_save);

        if (Transaction_Model::save($filtered_save_data))
        {
            $id = empty($filtered_save_data['id']) ? Transaction_Model::lastInsertId() : $filtered_save_data['id'];

            // Update recurrance
            if ($repeat)
            {
                $repeat['date_start'] = $filtered_save_data['date_occurred'] ?? '';
            }
            Transaction_Recurrance_Controller::save($id, $repeat, $update_children);
        }
        else
        {
            $success = false;
        }

        // Redirect based on selection
        if ($success)
        {
            switch($submit)
            {
                case 'apply':
                    // Redirect and load from id
                    $get = ['id' => $id];
                    if ($app_window) $get['app_window'] = 1;
                    $response->redirect('/transaction/form', $get);
                    break;
                case 'save_new':
                    $get = [];
                    if ($app_window) $get['app_window'] = 1;
                    $response->redirect('/transaction/form', $get);
                    break;
                case 'save_close':
                    if ($app_window)
                    {
                        $response->close_window('Transaction Saved');
                    }
                    $response->redirect('/transaction/list');
                    break;
            }
        }
        else
        {
            if ($app_window) $_GET['app_window'] = 1;

            // Redirect so POST doesn't mess with history
            $response->redirect('transaction/form', array_merge($_GET, $_POST));
        }
    }
}
if (!defined('MCPI_SKIP_AUTOROUTE'))
{
    Transaction_Controller::route();
}
